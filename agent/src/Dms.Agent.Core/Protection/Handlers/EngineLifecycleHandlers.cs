using System.IO.Compression;
using System.Security.Cryptography;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Handlers;

/// <summary>
/// <c>protection_engine_install</c>. Refused with <c>state_conflict</c> while the current session is protected (the installation would be
/// discarded at the next restart) and when the version is lower than the installed one (a downgrade needs <c>allow_downgrade: true</c> in the
/// payload). <c>sha256</c> and <c>size_bytes</c> are mandatory (SR-05). Downloads the artifact with the agent's download helper, verifies the
/// size and the SHA-256 (<c>download_failed</c> / <c>artifact_hash_mismatch</c>) before anything is unpacked, stages the package in an
/// owner-only folder, runs its <c>installer\install-engine.ps1</c> and then verifies through the engine's handshake that the requested version
/// is running. A repeated <c>command_id</c> returns the original outcome (durable journal).
/// </summary>
public sealed partial class ProtectionEngineInstallHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public const string InstallScriptName = "install-engine.ps1";
    public const string UninstallScriptName = "uninstall-engine.ps1";

    public override string JobType => ProtectionJobTypes.EngineInstall;

    protected override bool IdempotentByCommandId => true;

    [GeneratedRegex("^[0-9a-fA-F]{64}$")]
    private static partial Regex Sha256Pattern();

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string version = payload.RequireString("version").Trim();
        string url = payload.RequireString("artifact_url").Trim();
        string sha256 = payload.RequireString("sha256").Trim();
        long size = payload.GetLong("size_bytes") ?? throw new PayloadException("'size_bytes' is required.");
        bool allowDowngrade = payload.GetBool("allow_downgrade") ?? false;
        if (!EngineVersion.TryParse(version, out ParsedEngineVersion requested))
        {
            throw new PayloadException("'version' must look like 1.2.3 (optionally with a -prerelease or +build suffix).");
        }

        if (!Sha256Pattern().IsMatch(sha256))
        {
            throw new PayloadException("'sha256' must be 64 hexadecimal characters.");
        }

        if (size <= 0)
        {
            throw new PayloadException("'size_bytes' must be positive.");
        }

        if (!Uri.TryCreate(url, UriKind.Absolute, out Uri? uri) || uri.Scheme is not ("https" or "http"))
        {
            throw new PayloadException("'artifact_url' must be an http(s) URL.");
        }

        // 1. Anything installed while the system volume is protected is discarded at the next restart: refuse instead of reporting a false success.
        // A frozen data volume (native provider, D:/E:) does not matter: the engine lives on the system volume.
        ProtectionSnapshot snapshot = await Runtime.Reports.GetSnapshotAsync(TimeSpan.Zero, cancellationToken).ConfigureAwait(false);
        if (snapshot.SystemVolumeChangesDiscarded && !snapshot.MaintenanceActive)
        {
            return await FailAsync(
                FreezeErrors.StateConflict,
                "The current session is protected: an engine installation would be discarded at the next restart. Thaw the device (protection_set_mode thawed with a restart), install, then freeze it again. With the DMS native (vhdx) provider an installation made in the thawed session becomes part of the next baseline when the device is frozen again; one made in a frozen or transition session is lost.",
                cancellationToken).ConfigureAwait(false);
        }

        var warnings = new List<string>();
        if (snapshot.Undetermined)
        {
            warnings.Add("The protection state could not be determined; if the device is protected the installation will be discarded at the next restart.");
        }

        // 2. An older engine than the installed one is only accepted when the job says so explicitly (SECURITY_MODEL section 8). The installed version
        // is the engine's own answer or, when it does not answer, the version of its program file.
        string? installedText = snapshot.EngineVersion ?? Runtime.ReadInstalledEngineVersion(Runtime.Paths);
        if (installedText is not null && EngineVersion.TryParse(installedText, out ParsedEngineVersion installed))
        {
            if (EngineVersion.Compare(requested, installed) < 0)
            {
                if (!allowDowngrade)
                {
                    return await FailAsync(
                        FreezeErrors.StateConflict,
                        $"The installed engine is {installedText}; {version} is lower. A downgrade is only accepted when the job carries allow_downgrade.",
                        cancellationToken).ConfigureAwait(false);
                }

                warnings.Add($"A downgrade from {installedText} to {version} was explicitly allowed.");
            }
        }
        else if (snapshot.EngineInstalled)
        {
            warnings.Add("The installed engine version is not known (the engine did not answer), so the package could not be checked against a downgrade.");
        }

        bool upgrade = snapshot.EngineInstalled;
        string stage = Path.Combine(Runtime.Paths.EngineStagingRoot, Guid.NewGuid().ToString("N"));
        string? downloadedPath = null;
        try
        {
            // 3. A protected place for the package, before anything is downloaded: it is unpacked and run there as SYSTEM.
            CleanStaleStaging();
            if (PrepareStaging(stage) is { } stagingProblem)
            {
                return await FailAsync(FreezeErrors.InstallFailed, stagingProblem, cancellationToken).ConfigureAwait(false);
            }

            // Download.
            DownloadedArtifact artifact;
            try
            {
                artifact = await Runtime.Downloader.DownloadAsync(url, $"dms-freeze-{version}-win-x64.zip", cancellationToken).ConfigureAwait(false);
                downloadedPath = artifact.Path;
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception ex)
            {
                return await FailAsync(FreezeErrors.DownloadFailed, $"The engine package could not be downloaded: {ex.Message}", cancellationToken).ConfigureAwait(false);
            }

            // 4. Verify what arrived: size first (a short file is a failed download), then the hash (a different file is a mismatch).
            if (artifact.SizeBytes != size)
            {
                return await FailAsync(
                    FreezeErrors.DownloadFailed,
                    $"The downloaded package is {artifact.SizeBytes} bytes; {size} bytes were expected.",
                    cancellationToken).ConfigureAwait(false);
            }

            if (!string.Equals(artifact.Sha256Hex, sha256, StringComparison.OrdinalIgnoreCase))
            {
                return await FailAsync(
                    FreezeErrors.ArtifactHashMismatch,
                    "The SHA-256 of the downloaded package does not match the one the server announced. The package was not used.",
                    cancellationToken).ConfigureAwait(false);
            }

            // 5. Stage in the protected folder (the installer runs as SYSTEM): copy, re-verify the copy, extract the copy.
            string stagedZip = Path.Combine(stage, "package.zip");
            File.Copy(artifact.Path, stagedZip, overwrite: true);
            if (!string.Equals(Sha256OfFile(stagedZip), sha256, StringComparison.OrdinalIgnoreCase))
            {
                return await FailAsync(FreezeErrors.ArtifactHashMismatch, "The staged copy of the package does not match the announced SHA-256.", cancellationToken).ConfigureAwait(false);
            }

            string extracted = Path.Combine(stage, "package");
            try
            {
                ZipFile.ExtractToDirectory(stagedZip, extracted, overwriteFiles: false);
            }
            catch (Exception ex) when (ex is InvalidDataException or IOException or UnauthorizedAccessException)
            {
                return await FailAsync(FreezeErrors.InstallFailed, $"The package is not a valid archive: {ex.Message}", cancellationToken).ConfigureAwait(false);
            }

            string? script = FindInstaller(extracted);
            if (script is null)
            {
                return await FailAsync(
                    FreezeErrors.InstallFailed,
                    $"The package does not contain installer\\{InstallScriptName} next to a bin\\ folder with the engine.",
                    cancellationToken).ConfigureAwait(false);
            }

            // 6. Install. The installer verifies SHA256SUMS, copies the program files, registers and starts the service and checks its handshake.
            var arguments = new List<string> { "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", script };
            if (upgrade)
            {
                arguments.Add("-Upgrade");
            }

            ProcessResult run;
            using (EngineServiceStarter.Suspend())
            {
                // The installer stops the service for an upgrade on purpose; the agent must not start it again in the middle.
                run = await Runtime.Processes.RunAsync(
                    new ProcessRequest(Runtime.Paths.PowerShellExe, arguments, TimeSpan.FromMinutes(15)), cancellationToken).ConfigureAwait(false);
            }
            var response = new Dictionary<string, object?>
            {
                ["version"] = version,
                ["upgrade"] = upgrade,
                ["installer_exit_code"] = run.ExitCode,
                ["installer_output_tail"] = Tail(run.StandardOutput + Environment.NewLine + run.StandardError, 25),
            };

            if (!run.Started)
            {
                return await FailAsync(FreezeErrors.InstallFailed, $"The installer could not be started: {run.StartError}", cancellationToken, extra: response).ConfigureAwait(false);
            }

            if (run.TimedOut)
            {
                return await FailAsync(FreezeErrors.Timeout, "The engine installer did not finish within 15 minutes.", cancellationToken, extra: response).ConfigureAwait(false);
            }

            if (run.ExitCode != 0)
            {
                string code = run.ExitCode == 5 ? FreezeErrors.NotElevated : FreezeErrors.InstallFailed;
                return await FailAsync(code, $"The engine installer failed (exit code {run.ExitCode}).", cancellationToken, extra: response).ConfigureAwait(false);
            }

            // 7. Verify with the engine's own handshake: the service must be running and report the requested version.
            HelloResult? hello = null;
            Exception? helloFailure = null;
            for (int attempt = 1; attempt <= 3 && hello is null; attempt++)
            {
                try
                {
                    hello = await Runtime.Engine.HelloAsync(cancellationToken).ConfigureAwait(false);
                }
                catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
                {
                    throw;
                }
                catch (Exception ex)
                {
                    helloFailure = ex;
                    if (attempt < 3)
                    {
                        await Runtime.Delay(TimeSpan.FromSeconds(2), cancellationToken).ConfigureAwait(false);
                    }
                }
            }

            if (hello is null)
            {
                return await FailAsync(
                    FreezeErrors.InstallFailed,
                    $"The installer reported success but the engine does not answer its handshake: {helloFailure?.Message}",
                    cancellationToken, extra: response).ConfigureAwait(false);
            }

            response["engine_version"] = hello.Version;
            if (!string.Equals(NormalizeVersion(hello.Version), NormalizeVersion(version), StringComparison.OrdinalIgnoreCase))
            {
                return await FailAsync(
                    FreezeErrors.VerificationFailed,
                    $"The engine reports version {hello.Version}, but {version} was requested.",
                    cancellationToken, extra: response).ConfigureAwait(false);
            }

            // The release's installer does not copy its uninstall script to the install directory; keep both so that a later
            // protection_engine_uninstall can run the script with its own refusal rules.
            KeepInstallerScripts(script);

            response["message"] = upgrade ? $"The engine was upgraded to {hello.Version}." : $"The engine {hello.Version} was installed.";
            if (warnings.Count > 0)
            {
                response["warnings"] = warnings;
            }

            return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            TryDelete(stage);
            if (downloadedPath is not null)
            {
                TryDeleteFile(downloadedPath);
            }
        }
    }

    /// <summary>Finds <c>installer\install-engine.ps1</c> in an extracted release (the release folder holds <c>bin\</c> and <c>installer\</c>).</summary>
    internal static string? FindInstaller(string extractedRoot)
    {
        if (!Directory.Exists(extractedRoot))
        {
            return null;
        }

        foreach (string candidate in Directory.EnumerateFiles(extractedRoot, InstallScriptName, SearchOption.AllDirectories))
        {
            string? installerDir = Path.GetDirectoryName(candidate);
            string? releaseRoot = installerDir is null ? null : Path.GetDirectoryName(installerDir);
            if (installerDir is not null
                && string.Equals(Path.GetFileName(installerDir), "installer", StringComparison.OrdinalIgnoreCase)
                && releaseRoot is not null
                && File.Exists(Path.Combine(releaseRoot, "bin", "Dms.Freeze.Service.exe")))
            {
                return candidate;
            }
        }

        return null;
    }

    /// <summary>
    /// Removes staging folders left behind by an install that was interrupted (the agent or the device stopped in the middle). A folder
    /// younger than two hours may belong to a run that is still going and is left alone.
    /// </summary>
    private void CleanStaleStaging()
    {
        try
        {
            string root = Runtime.Paths.EngineStagingRoot;
            if (!Directory.Exists(root) || SafeFolder.IsLink(new DirectoryInfo(root)))
            {
                return; // never walk through a link: it could point anywhere
            }

            DateTime cutoff = DateTime.UtcNow - TimeSpan.FromHours(2);
            foreach (string directory in Directory.EnumerateDirectories(root))
            {
                var info = new DirectoryInfo(directory);

                // Only the agent's own per-run folders (their names are GUIDs), and never a link.
                if (SafeFolder.IsAgentFolderName(info.Name) && !SafeFolder.IsLink(info) && info.LastWriteTimeUtc < cutoff)
                {
                    TryDelete(directory);
                }
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            Runtime.Log.Warning("Stale engine staging folders could not be cleaned up.", ex);
        }
    }

    private void KeepInstallerScripts(string installScriptPath)
    {
        try
        {
            string? sourceDir = Path.GetDirectoryName(installScriptPath);
            if (sourceDir is null)
            {
                return;
            }

            string target = Path.Combine(Runtime.Paths.EngineInstallDirectory, "installer");
            Directory.CreateDirectory(target);
            foreach (string name in new[] { InstallScriptName, UninstallScriptName })
            {
                string source = Path.Combine(sourceDir, name);
                if (File.Exists(source))
                {
                    File.Copy(source, Path.Combine(target, name), overwrite: true);
                }
            }
        }
        catch (Exception ex)
        {
            Runtime.Log.Warning("The engine installer scripts could not be kept in the install directory.", ex);
        }
    }

    /// <summary>
    /// Creates the staging root and this run's folder, refuses either when it is a link, and restricts both to SYSTEM and Administrators. The
    /// installer inside the package runs as SYSTEM, so a folder that somebody else can write to is not acceptable and the install is not attempted.
    /// Returns what is wrong, or <c>null</c>.
    /// </summary>
    private string? PrepareStaging(string stage)
    {
        try
        {
            SafeFolder.EnsureNoLinks(Runtime.Paths.EngineStagingRoot, levels: 2); // ...\DMS Agent\engine-staging
            Directory.CreateDirectory(stage);
            if (SafeFolder.IsLink(new DirectoryInfo(stage)))
            {
                return "The staging folder is a link and cannot be used.";
            }

            if (Runtime.HardenDirectory is { } harden)
            {
                harden(Runtime.Paths.EngineStagingRoot);
                harden(stage);
            }

            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.SecurityException)
        {
            return $"The staging folder cannot be used safely: {ex.Message}";
        }
    }

    internal static string NormalizeVersion(string? version)
    {
        string text = (version ?? string.Empty).Trim();
        int plus = text.IndexOf('+');
        if (plus >= 0)
        {
            text = text[..plus];
        }

        return text.TrimStart('v', 'V');
    }

    internal static string Sha256OfFile(string path)
    {
        using FileStream stream = File.OpenRead(path);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    internal static string[] Tail(string text, int lines) =>
        text.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries)
            .Select(line => ProtectionLogRedactor.Sanitize(line.Length > 400 ? line[..400] : line))
            .TakeLast(lines)
            .ToArray();

    private static void TryDelete(string directory)
    {
        try
        {
            if (Directory.Exists(directory))
            {
                Directory.Delete(directory, recursive: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }

    private static void TryDeleteFile(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.Delete(path);
                string? directory = Path.GetDirectoryName(path);
                if (directory is not null && Directory.Exists(directory) && !Directory.EnumerateFileSystemEntries(directory).Any())
                {
                    Directory.Delete(directory);
                }
            }
        }
        catch
        {
            // Best effort.
        }
    }
}

/// <summary>
/// <c>protection_engine_uninstall</c>: runs the installed <c>uninstall-engine.ps1</c>, which has its own refusal rules (it refuses while
/// protection is active in the current or next session, while maintenance runs, while a restart is pending or when the engine's state
/// cannot be read; there is no override). The agent checks the same condition first so that the refusal is a clean
/// <c>state_conflict</c>, and maps the script's exit code 4 to <c>state_conflict</c> as well. The engine's data directory is kept.
/// </summary>
public sealed class ProtectionEngineUninstallHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.EngineUninstall;

    protected override bool IdempotentByCommandId => true;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        ProtectionReport? report = await Runtime.Reports.TryCollectAsync(cancellationToken, forceFresh: true).ConfigureAwait(false);
        if (report is { Source: ReportSource.Engine })
        {
            string? blocker = Blocker(report);
            if (blocker is not null)
            {
                return await FailAsync(FreezeErrors.StateConflict, blocker, cancellationToken).ConfigureAwait(false);
            }
        }

        if (report is { Engine.Installed: false })
        {
            return await SuccessAsync(
                new Dictionary<string, object?> { ["message"] = "The protection engine is not installed.", ["engine_removed"] = true },
                cancellationToken).ConfigureAwait(false);
        }

        string? script = FindUninstaller();
        if (script is null)
        {
            return await FailAsync(
                FreezeErrors.InstallFailed,
                $"{ProtectionEngineInstallHandler.UninstallScriptName} was not found in the engine install directory. It is kept there when the agent installs the engine; remove an engine that was installed by hand with its own release package.",
                cancellationToken).ConfigureAwait(false);
        }

        ProcessResult run;
        using (EngineServiceStarter.Suspend())
        {
            // The uninstaller stops and deletes the service; the agent must not fight it.
            run = await Runtime.Processes.RunAsync(
                new ProcessRequest(
                    Runtime.Paths.PowerShellExe,
                    ["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", script],
                    TimeSpan.FromMinutes(10)),
                cancellationToken).ConfigureAwait(false);
        }

        var response = new Dictionary<string, object?>
        {
            ["uninstaller_exit_code"] = run.ExitCode,
            ["uninstaller_output_tail"] = ProtectionEngineInstallHandler.Tail(run.StandardOutput + Environment.NewLine + run.StandardError, 25),
        };

        if (!run.Started)
        {
            return await FailAsync(FreezeErrors.InstallFailed, $"The uninstaller could not be started: {run.StartError}", cancellationToken, extra: response).ConfigureAwait(false);
        }

        if (run.TimedOut)
        {
            return await FailAsync(FreezeErrors.Timeout, "The engine uninstaller did not finish within 10 minutes.", cancellationToken, extra: response).ConfigureAwait(false);
        }

        if (run.ExitCode != 0)
        {
            (string code, string message) = run.ExitCode switch
            {
                4 => (FreezeErrors.StateConflict, "The uninstaller refused: protection is (or may be) active, a maintenance window is running, a restart is pending or the engine state cannot be read."),
                5 => (FreezeErrors.NotElevated, "The uninstaller needs an elevated process."),
                _ => (FreezeErrors.InstallFailed, $"The engine uninstaller failed (exit code {run.ExitCode})."),
            };
            return await FailAsync(code, message, cancellationToken, extra: response).ConfigureAwait(false);
        }

        // Verify: the service key must be gone. A fresh look is needed: the probe report from before the script may still be cached.
        ProtectionReport? after = await Runtime.Reports.TryCollectAsync(cancellationToken, forceFresh: true).ConfigureAwait(false);
        if (after is { Engine.Installed: true })
        {
            return await FailAsync(FreezeErrors.InstallFailed, "The uninstaller reported success but the engine service is still registered.", cancellationToken, extra: response).ConfigureAwait(false);
        }

        response["engine_removed"] = true;
        response["message"] = "The protection engine was removed. Its data directory was kept.";
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }

    /// <summary>The reason an engine uninstall must be refused (positive evidence of protection), or <c>null</c>.</summary>
    internal static string? Blocker(ProtectionReport report)
    {
        string? volume = report.Volumes.FirstOrDefault(v => v.ProtectedCurrent == true)?.Volume;
        if (volume is not null || report.EffectiveState is EffectiveState.Protected or EffectiveState.Partial)
        {
            return $"Protection is active in the current session{(volume is null ? string.Empty : $" (volume {volume})")}; thaw the device and restart it before the engine is removed.";
        }

        volume = report.Volumes.FirstOrDefault(v => v.ProtectedNext == true)?.Volume;
        if (volume is not null)
        {
            return $"Protection is configured for the next session (volume {volume}); thaw the device before the engine is removed.";
        }

        return null;
    }

    private string? FindUninstaller()
    {
        string dir = Runtime.Paths.EngineInstallDirectory;
        foreach (string candidate in new[]
        {
            Path.Combine(dir, "installer", ProtectionEngineInstallHandler.UninstallScriptName),
            Path.Combine(dir, ProtectionEngineInstallHandler.UninstallScriptName),
        })
        {
            if (File.Exists(candidate))
            {
                return candidate;
            }
        }

        return null;
    }
}
