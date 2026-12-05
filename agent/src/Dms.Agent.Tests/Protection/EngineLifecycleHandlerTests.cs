using System.IO.Compression;
using System.Security.Cryptography;
using System.Text;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

internal static class EngineRelease
{
    /// <summary>A release package laid out like the one the engine's release script builds (bin\, installer\, SHA256SUMS).</summary>
    public static byte[] CreatePackage(string version, bool includeInstaller = true)
    {
        using var buffer = new MemoryStream();
        using (var zip = new ZipArchive(buffer, ZipArchiveMode.Create, leaveOpen: true))
        {
            string root = $"dms-freeze-{version}-win-x64/";
            void Add(string name, string content)
            {
                ZipArchiveEntry entry = zip.CreateEntry(root + name);
                using var writer = new StreamWriter(entry.Open(), new UTF8Encoding(false));
                writer.Write(content);
            }

            Add("bin/Dms.Freeze.Service.exe", "binary placeholder");
            Add("bin/dmsfreeze.exe", "binary placeholder");
            if (includeInstaller)
            {
                Add("installer/install-engine.ps1", "# test installer: never executed");
                Add("installer/uninstall-engine.ps1", "# test uninstaller: never executed");
            }

            Add("SHA256SUMS", string.Empty);
            Add("VERSION", version);
        }

        return buffer.ToArray();
    }

    public static string Sha256(byte[] bytes) => Convert.ToHexString(SHA256.HashData(bytes)).ToLowerInvariant();

    public static ProtectionReport ProbeReport(bool installed) => new()
    {
        Source = ReportSource.AgentProbe,
        EffectiveState = EffectiveState.Unprotected,
        Engine = new EngineInfo { Installed = installed, Reachable = false },
    };
}

public class EngineInstallHandlerTests
{
    private const string Url = "https://dms.example/api/v1/protection/engine-releases/abc/download?expires=1&signature=zz";

    private static object Payload(byte[] package, string version = "0.2.0", long? size = null, string? sha = null) => new
    {
        version,
        artifact_url = Url,
        sha256 = sha ?? EngineRelease.Sha256(package),
        size_bytes = size ?? package.Length,
        command_id = Envelopes.NewId(),
    };

    /// <summary>The "installer" the fake process runner pretends to run: it brings the simulated engine up with the given version.</summary>
    private static void InstallerBringsEngineUp(TestEnv env, string version, int exitCode = 0)
    {
        env.Processes.Handler = request =>
        {
            if (request.Arguments.Any(a => a.EndsWith("install-engine.ps1", StringComparison.OrdinalIgnoreCase)))
            {
                if (exitCode == 0)
                {
                    env.Engine.Installed = true;
                    env.Engine.Version = version;
                }

                return new ProcessResult(exitCode, "[install] Done." + Environment.NewLine, exitCode == 0 ? string.Empty : "installer failed");
            }

            return ProcessResult.Ok();
        };
    }

    [Fact]
    public async Task Install_IsRefusedWithStateConflictWhileTheCurrentSessionIsProtected()
    {
        using var env = new TestEnv();
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Contains("discarded", run.Result.Str("message"));
        Assert.Empty(env.Downloader.Requests); // nothing was downloaded
        Assert.Empty(env.Processes.Requests); // nothing was run
    }

    [Fact]
    public async Task Install_WhenThawed_DownloadsVerifiesStagesRunsTheInstallerAndChecksTheVersion()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.Installed = false;
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) };
        });
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0");
        env.Engine.RecoveryKey = new RecoveryKeyReport { KeyId = "key-1", SecretB64 = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=" };

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.Equal("0.2.0", run.Result.Str("engine_version"));
        Assert.False(run.Result.GetProperty("upgrade").GetBoolean());
        Assert.Equal(0, run.Result.GetProperty("installer_exit_code").GetInt32());
        Assert.Contains("0.2.0", run.Result.Str("message"));
        var download = Assert.Single(env.Downloader.Requests);
        Assert.Equal(Url, download.Url);

        ProcessRequest install = Assert.Single(env.Processes.Requests);
        Assert.Equal(env.Paths.PowerShellExe, install.FileName);
        Assert.Contains("-NoProfile", install.Arguments);
        Assert.Contains("-File", install.Arguments);
        Assert.EndsWith(Path.Combine("installer", "install-engine.ps1"), install.Arguments[install.Arguments.ToList().IndexOf("-File") + 1], StringComparison.OrdinalIgnoreCase);
        Assert.DoesNotContain("-Upgrade", install.Arguments);

        // The uninstall script is kept next to the engine because the release installer does not copy it.
        Assert.True(File.Exists(Path.Combine(env.Paths.EngineInstallDirectory, "installer", "uninstall-engine.ps1")));
        // The staging folder and the downloaded package are cleaned up.
        Assert.False(Directory.Exists(env.Paths.EngineStagingRoot) && Directory.EnumerateFileSystemEntries(env.Paths.EngineStagingRoot).Any());
        Assert.True(DownloadsEmpty(env));
    }

    private static bool DownloadsEmpty(TestEnv env)
    {
        string downloads = Path.Combine(env.Root, "downloads");
        return !Directory.Exists(downloads) || !Directory.EnumerateFileSystemEntries(downloads).Any();
    }

    [Fact]
    public async Task Install_OnAnInstalledEngine_UsesUpgrade()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("upgrade").GetBoolean());
        Assert.Contains("-Upgrade", Assert.Single(env.Processes.Requests).Arguments);
    }

    [Fact]
    public async Task Install_WrongSize_IsADownloadFailure()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, size: package.Length + 10));

        Assert.Equal("failed", run.Status);
        Assert.Equal("download_failed", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task Install_WrongHash_IsAnArtifactHashMismatch_AndNothingIsRun()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, sha: new string('a', 64)));

        Assert.Equal("failed", run.Status);
        Assert.Equal("artifact_hash_mismatch", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests);
        Assert.True(DownloadsEmpty(env)); // the unverified package is removed
    }

    [Fact]
    public async Task Install_DownloadError_IsDownloadFailed()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Failure = new HttpRequestException("connection refused");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("download_failed", run.Result.Str("error_code"));
        Assert.Contains("connection refused", run.Result.Str("message"));
    }

    [Fact]
    public async Task Install_WhenTheEngineReportsAnotherVersion_FailsVerification()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.1.0"); // the "installer" leaves the old version running

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("failed", run.Status);
        Assert.Equal("verification_failed", run.Result.Str("error_code"));
        Assert.Equal("0.1.0", run.Result.Str("engine_version"));
    }

    [Theory]
    [InlineData(1, "install_failed")]
    [InlineData(2, "install_failed")]
    [InlineData(3, "install_failed")]
    [InlineData(5, "not_elevated")]
    public async Task Install_InstallerExitCodes_MapToErrorCodes(int exitCode, string expected)
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0", exitCode);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("failed", run.Status);
        Assert.Equal(expected, run.Result.Str("error_code"));
        Assert.Equal(exitCode, run.Result.GetProperty("installer_exit_code").GetInt32());
    }

    [Fact]
    public async Task Install_InstallerTimeout_IsATimeout()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        env.Processes.Handler = _ => new ProcessResult(-1, string.Empty, string.Empty, TimedOut: true);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("timeout", run.Result.Str("error_code"));
    }

    [Fact]
    public async Task Install_WhenTheEngineDoesNotAnswerAfterAnInstallerSuccess_IsInstallFailed()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        env.Engine.Fail("hello", new FreezeEngineUnavailableException("not running", serviceNotRunning: true));

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("install_failed", run.Result.Str("error_code"));
        Assert.Equal(3, env.Engine.CountCalls("hello")); // retried before giving up
    }

    [Fact]
    public async Task Install_PackageWithoutInstaller_IsInstallFailed()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] package = EngineRelease.CreatePackage("0.2.0", includeInstaller: false);
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("install_failed", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task Install_NotAnArchive_IsInstallFailed()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        byte[] notAZip = Encoding.UTF8.GetBytes("this is not a zip file");
        env.Downloader.Content = notAZip;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(notAZip));

        Assert.Equal("install_failed", run.Result.Str("error_code"));
    }

    [Theory]
    [InlineData("bad version!", "https://x/y", "")]
    [InlineData("0.2.0", "ftp://x/y", "")]
    [InlineData("0.2.0", "file:///c:/x", "")]
    [InlineData("0.2.0", "https://x/y", "not-a-hash")]
    public async Task Install_RejectsMalformedPayloads(string version, string url, string sha)
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);

        var run = await HandlerRun.RunAsync(
            new ProtectionEngineInstallHandler(env.Runtime),
            new { version, artifact_url = url, sha256 = sha.Length == 0 ? new string('b', 64) : sha, size_bytes = 10 });

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Empty(env.Downloader.Requests);
    }

    [Fact]
    public async Task Install_WhenTheStateIsUndetermined_ProceedsWithAWarning()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport { Source = ReportSource.AgentProbe, EffectiveState = EffectiveState.Unknown, Engine = new EngineInfo { Installed = false } },
        });
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        env.Engine.Installed = false;
        InstallerBringsEngineUp(env, "0.2.0");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.Contains("could not be determined", run.Result.GetProperty("warnings")[0].GetString());
    }
}

public class EngineUninstallHandlerTests
{
    private static void PlaceUninstaller(TestEnv env)
    {
        string dir = Path.Combine(env.Paths.EngineInstallDirectory, "installer");
        Directory.CreateDirectory(dir);
        File.WriteAllText(Path.Combine(dir, "uninstall-engine.ps1"), "# test uninstaller: never executed");
    }

    private static TestEnv ThawedEnv()
    {
        var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
        });
        PlaceUninstaller(env);
        return env;
    }

    [Theory]
    [InlineData(false)] // protected in the current session
    [InlineData(true)] // protected for the next session only
    public async Task Uninstall_IsRefusedWithStateConflict_WhileProtectedInTheCurrentOrNextSession(bool nextOnly)
    {
        using var env = new TestEnv();
        PlaceUninstaller(env);
        if (nextOnly)
        {
            env.Engine.SessionThawed = true;
            env.Engine.RequestedMode = RequestedMode.Frozen; // thawed now, frozen from the next restart
        }

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { reason = "retire device", command_id = Envelopes.NewId() });

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests); // the uninstaller was not even started
    }

    [Fact]
    public async Task Uninstall_WhenUnprotected_RunsTheInstalledScript_AndVerifiesTheServiceIsGone()
    {
        using var env = ThawedEnv();
        bool removed = false;
        env.ReportSource = new ScriptedReportSource
        {
            Handler = _ => removed ? EngineRelease.ProbeReport(installed: false) : env.Engine.BuildReport(),
        };
        env.RebuildRuntime();
        env.Processes.Handler = request =>
        {
            removed = true;
            return new ProcessResult(0, "[uninstall] Done.", string.Empty);
        };

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { reason = "retire device" });

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("engine_removed").GetBoolean());
        ProcessRequest request = Assert.Single(env.Processes.Requests);
        Assert.Equal(env.Paths.PowerShellExe, request.FileName);
        Assert.EndsWith("uninstall-engine.ps1", request.Arguments[request.Arguments.ToList().IndexOf("-File") + 1]);
        Assert.DoesNotContain("-RemoveData", request.Arguments); // the engine's data directory is kept
        Assert.DoesNotContain("-EngineUnreachableOverride", request.Arguments); // the script's own refusal rules stay in force
    }

    [Fact]
    public async Task Uninstall_ScriptRefusal_ExitCode4_IsStateConflict()
    {
        using var env = ThawedEnv();
        env.Processes.Handler = _ => new ProcessResult(4, string.Empty, "Refusing to remove the DMS Freeze engine while the computer is (or may be) protected");

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { reason = "x" });

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Equal(4, run.Result.GetProperty("uninstaller_exit_code").GetInt32());
    }

    [Theory]
    [InlineData(1, "install_failed")]
    [InlineData(5, "not_elevated")]
    public async Task Uninstall_OtherExitCodes(int exitCode, string expected)
    {
        using var env = ThawedEnv();
        env.Processes.Handler = _ => new ProcessResult(exitCode, string.Empty, "boom");

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { });

        Assert.Equal(expected, run.Result.Str("error_code"));
    }

    [Fact]
    public async Task Uninstall_WhenTheServiceIsStillRegisteredAfterTheScript_Fails()
    {
        using var env = ThawedEnv(); // the simulated engine keeps answering: the service is "still registered"

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { });

        Assert.Equal("failed", run.Status);
        Assert.Equal("install_failed", run.Result.Str("error_code"));
        Assert.Contains("still registered", run.Result.Str("message"));
    }

    [Fact]
    public async Task Uninstall_WithoutTheScript_IsInstallFailed()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
        });

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { });

        Assert.Equal("install_failed", run.Result.Str("error_code"));
        Assert.Contains("uninstall-engine.ps1", run.Result.Str("message"));
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task Uninstall_WhenTheEngineIsNotInstalled_SucceedsWithoutRunningAnything()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.Installed = false;
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) };
        });

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { });

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("engine_removed").GetBoolean());
        Assert.Empty(env.Processes.Requests);
    }
}
