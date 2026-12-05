using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protection.Platform;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>Where an engine package is unpacked and run from as SYSTEM: a place a standard user cannot reach, never a link, never more than the agent's own folders.</summary>
public class EngineStagingSafetyTests
{
    private const string Url = "https://dms.example/api/v1/protection/engine-releases/abc/download?expires=1&signature=zz";

    private static Dictionary<string, object?> Payload(byte[] package) => new()
    {
        ["version"] = "0.2.0",
        ["artifact_url"] = Url,
        ["sha256"] = EngineRelease.Sha256(package),
        ["size_bytes"] = package.Length,
        ["command_id"] = Envelopes.NewId(),
    };

    private static TestEnv ThawedEnv() => new(e =>
    {
        e.Engine.SessionThawed = true;
        e.Engine.RequestedMode = RequestedMode.Thawed;
        e.Engine.Version = "0.1.0";
    });

    private static void InstallerBringsEngineUp(TestEnv env) =>
        env.Processes.Handler = request =>
        {
            if (request.Arguments.Any(a => a.EndsWith("install-engine.ps1", StringComparison.OrdinalIgnoreCase)))
            {
                env.Engine.Version = "0.2.0";
            }

            return new ProcessResult(0, "[install] Done.", string.Empty);
        };

    [Fact]
    public void TheStagingRoot_IsUnderProgramFiles_WhereAStandardUserCannotCreateFolders_NotUnderProgramData()
    {
        var paths = new ProtectionPaths(@"C:\ProgramData", @"C:\Program Files", @"C:\Windows\System32");

        Assert.Equal(@"C:\Program Files\DMS Agent\engine-staging", paths.EngineStagingRoot);
        Assert.False(paths.EngineStagingRoot.StartsWith(paths.ProgramData, StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public async Task TheCleanUp_OnlyRemovesOldFoldersWithTheNamesTheAgentGivesItsOwn()
    {
        using TestEnv env = ThawedEnv();
        string root = env.Paths.EngineStagingRoot;
        string oldOwn = Path.Combine(root, Guid.NewGuid().ToString("N"));
        string oldForeign = Path.Combine(root, "somebody-elses-folder");
        string oldUpper = Path.Combine(root, Guid.NewGuid().ToString("N").ToUpperInvariant()); // not the agent's spelling
        foreach (string folder in new[] { oldOwn, oldForeign, oldUpper })
        {
            Directory.CreateDirectory(folder);
            File.WriteAllText(Path.Combine(folder, "x.txt"), "content");
            Directory.SetLastWriteTimeUtc(folder, DateTime.UtcNow.AddHours(-9));
        }

        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.False(Directory.Exists(oldOwn));
        Assert.True(Directory.Exists(oldForeign));
        Assert.True(Directory.Exists(oldUpper));
    }

    [Fact]
    public async Task ALinkAsTheStagingRoot_IsNeverWalked_AndTheInstallIsRefused()
    {
        using TestEnv env = ThawedEnv();
        string victim = Path.Combine(env.Root, "victim");
        string victimFolder = Path.Combine(victim, Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(victimFolder);
        File.WriteAllText(Path.Combine(victimFolder, "precious.dll"), "do not delete");
        Directory.SetLastWriteTimeUtc(victimFolder, DateTime.UtcNow.AddDays(-30));
        TestLinks.MakeJunction(env.Paths.EngineStagingRoot, victim); // what a standard user could set up in a folder they can create
        try
        {
            byte[] package = EngineRelease.CreatePackage("0.2.0");
            env.Downloader.Content = package;

            var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

            Assert.Equal("failed", run.Status);
            Assert.Equal("install_failed", run.Result.Str("error_code"));
            Assert.Contains("link", run.Result.Str("message"));
            Assert.True(File.Exists(Path.Combine(victimFolder, "precious.dll")), "the folder behind the link must be left alone");
            Assert.Empty(env.Downloader.Requests);
            Assert.Empty(env.Processes.Requests);
        }
        finally
        {
            TestLinks.RemoveJunction(env.Paths.EngineStagingRoot);
        }
    }

    [Fact]
    public async Task WhenTheFolderCannotBeRestrictedToSystemAndAdministrators_NothingIsDownloadedOrRun()
    {
        using TestEnv env = ThawedEnv();
        ProtectionRuntime runtime = env.CreateRuntime(harden: _ => throw new UnauthorizedAccessException("access denied"));
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(runtime), Payload(package));

        Assert.Equal("failed", run.Status);
        Assert.Equal("install_failed", run.Result.Str("error_code"));
        Assert.Contains("staging folder", run.Result.Str("message"));
        Assert.Empty(env.Downloader.Requests);
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task BothTheRootAndTheRunsFolder_AreRestricted_BeforeAnythingIsPutInThem()
    {
        using TestEnv env = ThawedEnv();
        var restricted = new List<string>();
        bool downloadedFirst = false;
        ProtectionRuntime runtime = env.CreateRuntime(harden: path =>
        {
            restricted.Add(path);
            downloadedFirst |= env.Downloader.Requests.Count > 0;
        });
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.False(downloadedFirst, "the folders must be restricted before the package is downloaded");
        string[] staging = restricted.Where(p => p.StartsWith(env.Paths.EngineStagingRoot, StringComparison.OrdinalIgnoreCase)).ToArray(); // the journal restricts its own folder, too
        Assert.Equal(2, staging.Length);
        Assert.Equal(env.Paths.EngineStagingRoot, staging[0]);
        Assert.True(SafeFolder.IsAgentFolderName(Path.GetFileName(staging[1])));
    }

    [Theory]
    [InlineData("0123456789abcdef0123456789abcdef", true)]
    [InlineData("0123456789ABCDEF0123456789ABCDEF", false)]
    [InlineData("0123456789abcdef0123456789abcde", false)]
    [InlineData("0123456789abcdef0123456789abcdefg", false)]
    [InlineData("0123456789abcdef-0123456789abcdef", false)]
    [InlineData("stale", false)]
    [InlineData("", false)]
    public void TheAgentsFolderNames_AreExactlyThirtyTwoLowerCaseHexCharacters(string name, bool ownName)
    {
        Assert.Equal(ownName, SafeFolder.IsAgentFolderName(name));
    }

    [Fact]
    public void ALinkIsRecognisedAsALink_AndAFolderIsNot_AndAFolderBelowALinkCounts()
    {
        using TestEnv env = ThawedEnv();
        string target = Path.Combine(env.Root, "target");
        string link = Path.Combine(env.Root, "link");
        TestLinks.MakeJunction(link, target);
        try
        {
            Assert.True(SafeFolder.IsLink(new DirectoryInfo(link)));
            Assert.False(SafeFolder.IsLink(new DirectoryInfo(target)));
            Assert.False(SafeFolder.IsLink(new DirectoryInfo(Path.Combine(env.Root, "missing"))));
            Assert.Throws<IOException>(() => SafeFolder.EnsureNoLinks(Path.Combine(link, "below"), levels: 2));
            SafeFolder.EnsureNoLinks(Path.Combine(link, "below"), levels: 1); // only the folder itself is looked at with one level
            SafeFolder.EnsureNoLinks(Path.Combine(env.Root, "plain", "deeper"), levels: 4);
        }
        finally
        {
            TestLinks.RemoveJunction(link);
        }
    }
}

/// <summary>What <c>uninstall_agent</c> may delete: never the engine's folders, never an ancestor of them, never a system folder, only canonical paths.</summary>
public class AgentUninstallTargetTests
{
    private static object ConfirmedPayload(string? installDir, string? dataDir) => new Dictionary<string, object?>
    {
        ["admin_confirmed"] = true,
        ["admin_confirmed_at"] = DateTimeOffset.UtcNow.ToString("O"),
        ["admin_confirmation_nonce"] = "n-1",
        ["service_name"] = "DMSAgent",
        ["install_dir"] = installDir,
        ["data_dir"] = dataDir,
    };

    private static async Task<(string Status, JsonElement Result, FakeLauncher Launcher)> RunAsync(TestEnv env, string? installDir, string? dataDir)
    {
        var launcher = new FakeLauncher();
        var handler = new AgentUninstallHandler(env.Reports, launcher, env.Paths.ProgramData);
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("uninstall_agent", ConfirmedPayload(installDir, dataDir)), CancellationToken.None);
        return (status, JsonSerializer.SerializeToElement(result), launcher);
    }

    private static TestEnv ThawedEnv() => new(e =>
    {
        e.Engine.SessionThawed = true;
        e.Engine.RequestedMode = RequestedMode.Thawed;
    });

    [Fact]
    public async Task TheDefaultFolders_AreAccepted_AndSoIsACustomLocation()
    {
        using TestEnv env = ThawedEnv();

        var standard = await RunAsync(env, @"C:\Program Files\DMS Agent", Path.Combine(env.Paths.ProgramData, "DMS"));
        var custom = await RunAsync(env, @"D:\Apps\DMS Agent", @"D:\Data\DMS");

        Assert.Equal("success", standard.Status);
        Assert.Equal("success", custom.Status);
        Assert.Single(standard.Launcher.Launched);
        Assert.Single(custom.Launcher.Launched);
        Assert.Equal(@"D:\Apps\DMS Agent", custom.Result.GetProperty("install_dir").GetString());
        Assert.Equal(@"D:\Data\DMS", custom.Result.GetProperty("data_dir").GetString());
    }

    [Theory]
    [InlineData("ancestor-of-the-engine-data")] // <ProgramData>\DMS: the script would remove it recursively, Freeze\secrets with it
    [InlineData("programdata-itself")]
    [InlineData("drive-root")]
    [InlineData("dotdot-into-the-engine-data")]
    [InlineData("the-engine-data")]
    [InlineData("the-engine-program")]
    [InlineData("above-the-engine-program")]
    [InlineData("inside-the-engine-program")]
    [InlineData("windows-itself")]
    [InlineData("inside-windows")]
    [InlineData("percent-variable")]
    [InlineData("relative")]
    [InlineData("unc")]
    [InlineData("extended-prefix")]
    [InlineData("quote")]
    public async Task AnInstallDir_ThatCouldReachTheEngineOrASystemFolder_OrIsNotACanonicalPath_IsRefused(string scenario)
    {
        using TestEnv env = ThawedEnv();
        string programData = env.Paths.ProgramData;
        string engineData = Path.Combine(programData, "DMS", "Freeze");
        string engineProgram = Path.Combine(programData, "Program Files", "DMS Freeze");
        string windows = Environment.GetFolderPath(Environment.SpecialFolder.Windows);
        string installDir = scenario switch
        {
            "ancestor-of-the-engine-data" => Path.Combine(programData, "DMS"),
            "programdata-itself" => programData,
            "drive-root" => Path.GetPathRoot(programData)!,
            "dotdot-into-the-engine-data" => Path.Combine(programData, "DMS", "Agent", "..", "Freeze"),
            "the-engine-data" => engineData,
            "the-engine-program" => engineProgram,
            "above-the-engine-program" => Path.GetDirectoryName(engineProgram)!,
            "inside-the-engine-program" => Path.Combine(engineProgram, "bin"),
            "windows-itself" => windows,
            "inside-windows" => Path.Combine(windows, "DMS Agent"),
            "percent-variable" => @"%ProgramData%\DMS",
            "relative" => "DMS Agent",
            "unc" => @"\\server\share\DMS Agent",
            "extended-prefix" => @"\\?\C:\Program Files\DMS Agent",
            _ => "C:\\Program Files\\DMS\" & calc & \"Agent",
        };

        var run = await RunAsync(env, installDir, Path.Combine(programData, "DMS"));

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(run.Launcher.Launched);
        Assert.False(Directory.Exists(Path.Combine(env.Paths.DmsDirectory, "SelfUninstall")));
    }

    [Theory]
    [InlineData("not-called-dms")]
    [InlineData("programdata-itself")]
    [InlineData("inside-the-engine-data")]
    [InlineData("dms-folder-inside-the-engine-data")]
    [InlineData("the-engine-data")]
    [InlineData("dotdot-into-the-engine-data")]
    [InlineData("percent-variable")]
    [InlineData("relative")]
    public async Task ADataDir_ThatIsNotTheAgentsOwnDmsFolder_OrReachesTheEngine_IsRefused(string scenario)
    {
        using TestEnv env = ThawedEnv();
        string programData = env.Paths.ProgramData;
        string engineData = Path.Combine(programData, "DMS", "Freeze");
        string dataDir = scenario switch
        {
            "not-called-dms" => Path.Combine(programData, "Packages"), // the script removes folders by name inside it
            "programdata-itself" => programData,
            "inside-the-engine-data" => Path.Combine(engineData, "state"),
            "dms-folder-inside-the-engine-data" => Path.Combine(engineData, "DMS"),
            "the-engine-data" => engineData,
            "dotdot-into-the-engine-data" => Path.Combine(programData, "DMS", "Agent", "..", "Freeze"),
            "percent-variable" => @"%ProgramData%\DMS",
            _ => "DMS",
        };

        var run = await RunAsync(env, @"C:\Program Files\DMS Agent", dataDir);

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(run.Launcher.Launched);
    }

    [Fact]
    public async Task ThePathsInTheScript_AreTheCanonicalOnes_NotWhatWasWritten()
    {
        using TestEnv env = ThawedEnv();

        var run = await RunAsync(env, @"C:\Program Files\DMS Agent\.\bin\..", Path.Combine(env.Paths.ProgramData, "DMS") + @"\.\");

        Assert.Equal("success", run.Status);
        Assert.Equal(@"C:\Program Files\DMS Agent", run.Result.GetProperty("install_dir").GetString());
        Assert.EndsWith(@"\DMS", run.Result.GetProperty("data_dir").GetString());
        string script = File.ReadAllText(run.Result.GetProperty("script_path").GetString()!);
        Assert.DoesNotContain(@"\.\", script);
        Assert.DoesNotContain(@"\..", script);
    }

    [Theory]
    [InlineData(@"C:\Program Files\DMS Agent", true)]
    [InlineData(@"c:/Program Files/DMS Agent/", true)]
    [InlineData(@"D:\x\..\y", true)]
    [InlineData(@"C:\", false)]
    [InlineData(@"C:", false)]
    [InlineData(@"C", false)]
    [InlineData(@"\\server\share\x", false)]
    [InlineData(@"\\?\C:\x", false)]
    [InlineData(@"..\x", false)]
    [InlineData(@"%SystemRoot%\x", false)]
    [InlineData("C:\\x\ty", false)]
    [InlineData("", false)]
    public void Canonicalising_AcceptsAbsoluteLocalPaths_AndNothingElse(string raw, bool accepted)
    {
        bool ok = AgentUninstallScript.TryCanonicalize(raw, out string canonical, out string problem);

        Assert.Equal(accepted, ok);
        if (accepted)
        {
            Assert.DoesNotContain("..", canonical);
            Assert.False(canonical.EndsWith('\\'));
            Assert.Equal(string.Empty, problem);
        }
        else
        {
            Assert.False(string.IsNullOrEmpty(problem));
        }
    }

    [Fact]
    public async Task AnEngineThatIsInstalledButGaveNoUsableAnswer_IsNotTreatedAsUnprotected()
    {
        using TestEnv env = new(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport
            {
                Source = ReportSource.AgentProbe,
                EffectiveState = EffectiveState.Unknown,
                Engine = new EngineInfo { Installed = true, Reachable = false },
            },
        });

        var run = await RunAsync(env, @"C:\Program Files\DMS Agent", Path.Combine(env.Paths.ProgramData, "DMS"));

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.GetProperty("error_code").GetString());
        Assert.Contains("cannot be determined", run.Result.GetProperty("message").GetString());
        Assert.Empty(run.Launcher.Launched);
    }

    [Fact]
    public async Task WithoutAnEngine_AnUndeterminedState_StillDoesNotBlockTheUninstall()
    {
        using TestEnv env = new(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport
            {
                Source = ReportSource.AgentProbe,
                EffectiveState = EffectiveState.Unknown,
                Engine = new EngineInfo { Installed = false, Reachable = false },
            },
        });

        var run = await RunAsync(env, @"C:\Program Files\DMS Agent", Path.Combine(env.Paths.ProgramData, "DMS"));

        Assert.Equal("success", run.Status);
    }
}

/// <summary>A restart that the agent asks for is never immediate: the result of the job has to be on its way before the machine goes down.</summary>
public class RestartDelayTests
{
    [Theory]
    [InlineData(0, 10)]
    [InlineData(3, 10)]
    [InlineData(10, 10)]
    [InlineData(120, 120)]
    [InlineData(3600, 3600)]
    public async Task APowerActionRestart_HasAtLeastTheMinimumDelay_AndTheResultSaysSo(int requested, int effective)
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", delay_seconds = requested });

        ProcessRequest request = Assert.Single(env.Processes.Requests);
        Assert.Equal(["/r", "/t", effective.ToString(), "/c", "DMS: this computer will restart."], request.Arguments);
        Assert.Equal(effective, run.Result.GetProperty("delay_seconds").GetInt32());
        Assert.Equal(requested, run.Result.GetProperty("requested_delay_seconds").GetInt32());
    }

    [Fact]
    public async Task LoggingOff_IsNotDelayed()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "logoff", delay_seconds = 0 });

        Assert.Equal("success", run.Status);
        Assert.Equal([2], env.Wts.LoggedOff); // at once
    }

    [Theory]
    [InlineData("now", 0, 10)]
    [InlineData("if_no_users", 4, 10)]
    [InlineData("now", 90, 90)]
    [InlineData("none", 0, 0)]
    public async Task ARestartThatTheEngineSchedulesForASetMode_HasTheMinimumDelay_ButAMissingRestartStaysMissing(string when, int requested, int effective)
    {
        using var env = new TestEnv();

        await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen", restart = new { when, delay_seconds = requested } });

        var request = Assert.IsType<SetModeRequest>(Assert.Single(env.Engine.Requests, r => r is SetModeRequest));
        Assert.Equal(effective, request.Restart!.DelaySeconds);
    }

    [Fact]
    public async Task ARestartInAConfigurePayload_HasTheMinimumDelay_AndIsNeverForcedPastTheRebootLoopGuard()
    {
        using var env = new TestEnv();

        await HandlerRun.RunAsync(
            new ProtectionConfigureHandler(env.Runtime),
            new { provider = "auto", volumes = new[] { new { volume = "C:", protect = true } }, restart = new { when = "now", delay_seconds = 0, force = true, message = "Restarting" } });

        var request = Assert.IsType<ConfigureRequest>(Assert.Single(env.Engine.Requests, r => r is ConfigureRequest));
        Assert.Equal(RestartWhen.Now, request.Restart!.When);
        Assert.Equal(RestartPolicy.MinDelaySeconds, request.Restart.DelaySeconds);
        Assert.False(request.Restart.Force);
        Assert.Equal("Restarting", request.Restart.Message);
    }

    [Theory]
    [InlineData("later")]
    [InlineData("1")]
    public async Task AConfigurePayloadWithAnInvalidRestart_IsRefusedBeforeTheEngineIsAsked(string when)
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(
            new ProtectionConfigureHandler(env.Runtime),
            new { provider = "auto", restart = new { when, delay_seconds = 5 } });

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Equal(0, env.Engine.CountCalls("configure"));
    }

    [Fact]
    public async Task AConfigurePayloadWithoutARestart_AsksForNone()
    {
        using var env = new TestEnv();

        await HandlerRun.RunAsync(new ProtectionConfigureHandler(env.Runtime), new { provider = "auto", volumes = new[] { new { volume = "C:", protect = true } } });

        var request = Assert.IsType<ConfigureRequest>(Assert.Single(env.Engine.Requests, r => r is ConfigureRequest));
        Assert.Null(request.Restart);
    }

    [Fact]
    public async Task AMaintenanceWindow_WhoseRestartDelayIsZero_AsksTheEngineForTheMinimumDelay()
    {
        using var h = new MaintenanceHarness();

        await h.StartAsync(MaintenanceHarness.Payload(Envelopes.NewId(), restartDelay: 0));

        var begin = Assert.Single(h.Engine.Requests.OfType<BeginMaintenanceRequest>());
        Assert.Equal(RestartPolicy.MinDelaySeconds, begin.Restart!.DelaySeconds);
        Assert.Equal(RestartPolicy.MinDelaySeconds, h.State!.RestartDelaySeconds);
    }

    [Fact]
    public async Task TheJournalIsWrittenBeforeTheReportIsCollected_SoARestartAtTheEndOfTheCommandCannotLoseIt()
    {
        string commandId = Envelopes.NewId();
        bool journalled = false;
        TestEnv? holder = null;
        using var env = new TestEnv(e =>
        {
            e.ReportSource = new ScriptedReportSource
            {
                Handler = _ =>
                {
                    journalled = holder!.Runtime.Journal.Find("power_action", commandId) is { State: JournalEntry.Succeeded };
                    return holder.Engine.BuildReport();
                },
            };
        });
        holder = env;

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", delay_seconds = 0, command_id = commandId });

        Assert.Equal("success", run.Status);
        Assert.True(journalled, "the outcome must be on disk by the time the post-operation report is collected");
        Assert.True(run.Result.Has("protection"));
    }
}

/// <summary>The installed engine version is read from its program file when the engine does not answer, so a stopped service does not hide a downgrade.</summary>
public class EngineVersionFallbackTests
{
    private const string Url = "https://dms.example/api/v1/protection/engine-releases/abc/download?expires=1&signature=zz";

    private static Dictionary<string, object?> Payload(byte[] package, bool allowDowngrade = false)
    {
        var payload = new Dictionary<string, object?>
        {
            ["version"] = "0.2.0",
            ["artifact_url"] = Url,
            ["sha256"] = EngineRelease.Sha256(package),
            ["size_bytes"] = package.Length,
        };
        if (allowDowngrade)
        {
            payload["allow_downgrade"] = true;
        }

        return payload;
    }

    private static TestEnv SilentEngineEnv() => new(e =>
    {
        e.Engine.SessionThawed = true;
        e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: true) }; // installed, but silent
    });

    private static void InstallerBringsEngineUp(TestEnv env) =>
        env.Processes.Handler = _ =>
        {
            env.Engine.Version = "0.2.0";
            return ProcessResult.Ok();
        };

    [Fact]
    public async Task ASilentEngine_WhoseProgramFileSaysItIsNewer_CannotBeDowngradedWithoutTheFlag()
    {
        using TestEnv env = SilentEngineEnv();
        ProtectionRuntime runtime = env.CreateRuntime(engineVersionOnDisk: _ => "0.3.0+abc123");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(runtime), Payload(package));

        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Contains("0.3.0+abc123", run.Result.Str("message"));
        Assert.Empty(env.Downloader.Requests);
    }

    [Fact]
    public async Task ASilentEngine_WhoseProgramFileSaysItIsOlder_IsUpgradedWithoutAWarning()
    {
        using TestEnv env = SilentEngineEnv();
        ProtectionRuntime runtime = env.CreateRuntime(engineVersionOnDisk: _ => "0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.False(run.Result.Has("warnings"));
    }

    [Fact]
    public async Task TheDowngradeFlag_StillAllowsItWhenOnlyTheProgramFileKnowsTheVersion()
    {
        using TestEnv env = SilentEngineEnv();
        ProtectionRuntime runtime = env.CreateRuntime(engineVersionOnDisk: _ => "0.3.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(runtime), Payload(package, allowDowngrade: true));

        Assert.Equal("success", run.Status);
        Assert.Contains("downgrade", run.Result.GetProperty("warnings")[0].GetString(), StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public async Task TheEnginesOwnAnswer_WinsOverTheProgramFile()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.Version = "0.1.0"; // the running engine says 0.1.0
        });
        ProtectionRuntime runtime = env.CreateRuntime(engineVersionOnDisk: _ => "9.9.9"); // a stale or odd file must not decide
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(runtime), Payload(package));

        Assert.Equal("success", run.Status);
    }
}

/// <summary>A fresh look when asked for one, no hammering of a probe that keeps failing, and the post-operation checks of the engine uninstaller.</summary>
public class ReportFreshnessTests
{
    private static ProtectionReport Probe(bool installed) => new()
    {
        Source = ReportSource.AgentProbe,
        EffectiveState = EffectiveState.Unprotected,
        Engine = new EngineInfo { Installed = installed, Reachable = false },
    };

    private static ProtectionReportService Service(IProtectionReportSource source, FakeClock clock, Func<bool> pipe) =>
        new(new FakeEngine(clock), source, null, new ProtectionReportServiceOptions { Clock = () => clock.Now, EnginePipeExists = pipe });

    [Fact]
    public async Task AProbeReportIsReused_ButAFreshLookIsNeverServedFromTheCache()
    {
        var clock = new FakeClock();
        var source = new ScriptedReportSource { Handler = _ => Probe(installed: true) };
        ProtectionReportService service = Service(source, clock, () => false);

        await service.TryCollectAsync(CancellationToken.None);
        await service.TryCollectAsync(CancellationToken.None);
        Assert.Equal(1, source.Calls); // cached

        await service.TryCollectAsync(CancellationToken.None, forceFresh: true);
        Assert.Equal(2, source.Calls);
    }

    [Fact]
    public async Task AProbeThatKeepsFailing_IsNotRunAtEveryCheckin_ButIsTriedAgainAfterAMinute_AndAlwaysWhenTheEngineIsThere()
    {
        var clock = new FakeClock();
        bool pipe = false;
        var source = new ScriptedReportSource { Handler = _ => throw new InvalidOperationException("WMI is broken") };
        ProtectionReportService service = Service(source, clock, () => pipe);

        Assert.Null(await service.TryCollectAsync(CancellationToken.None));
        Assert.Null(await service.TryCollectAsync(CancellationToken.None));
        clock.Advance(TimeSpan.FromSeconds(30));
        Assert.Null(await service.TryCollectAsync(CancellationToken.None));
        Assert.Equal(1, source.Calls); // the failure is remembered for a minute

        clock.Advance(TimeSpan.FromSeconds(40));
        Assert.Null(await service.TryCollectAsync(CancellationToken.None));
        Assert.Equal(2, source.Calls); // tried again

        pipe = true; // the engine is there: it is asked every time, whatever happened to the probe
        await service.TryCollectAsync(CancellationToken.None);
        await service.TryCollectAsync(CancellationToken.None);
        Assert.Equal(4, source.Calls);
    }

    [Fact]
    public async Task ACallerThatNeedsTheCurrentState_IsNotHeldBackByTheFailureBackoff()
    {
        var clock = new FakeClock();
        bool broken = true;
        var source = new ScriptedReportSource { Handler = _ => broken ? throw new InvalidOperationException("WMI is broken") : Probe(installed: false) };
        ProtectionReportService service = Service(source, clock, () => false);
        Assert.Null(await service.TryCollectAsync(CancellationToken.None));

        broken = false; // fixed a moment later
        Assert.Null(await service.TryCollectAsync(CancellationToken.None)); // an ordinary caller still waits out the minute
        Assert.Equal(1, source.Calls);

        ProtectionSnapshot snapshot = await service.GetSnapshotAsync(TimeSpan.Zero, CancellationToken.None); // "now" means now
        Assert.Equal(2, source.Calls);
        Assert.False(snapshot.EngineInstalled);
        Assert.Equal(EffectiveState.Unprotected, snapshot.EffectiveState);
    }

    [Fact]
    public async Task AnOrdinaryCaller_WhoseProbeJustFailed_GetsAnUndeterminedSnapshot_WithoutAskingTheProbeAgain()
    {
        var clock = new FakeClock();
        var source = new ScriptedReportSource { Handler = _ => throw new InvalidOperationException("WMI is broken") };
        ProtectionReportService service = Service(source, clock, () => false);
        await service.TryCollectAsync(CancellationToken.None);

        ProtectionSnapshot snapshot = await service.GetSnapshotAsync(TimeSpan.FromMinutes(1), CancellationToken.None);

        Assert.Equal(1, source.Calls);
        Assert.Equal(EffectiveState.Unknown, snapshot.EffectiveState);
        Assert.True(snapshot.Undetermined);
        Assert.False(snapshot.ProtectedInCurrentSession); // unknown is never protected
    }

    [Fact]
    public async Task TheUninstaller_DoesNotReportFailureAfterASuccessfulRemoval_BecauseOfAProbeReportFromBeforeTheScript()
    {
        bool removed = false;
        using var env = new TestEnv(e =>
        {
            e.EnginePipeExists = false; // the service is stopped: a cached probe report would be reused for minutes
            e.ReportSource = new ScriptedReportSource { Handler = _ => Probe(installed: !removed) };
        });
        string installer = Path.Combine(env.Paths.EngineInstallDirectory, "installer");
        Directory.CreateDirectory(installer);
        File.WriteAllText(Path.Combine(installer, "uninstall-engine.ps1"), "# test uninstaller: never executed");
        env.Processes.Handler = _ =>
        {
            removed = true; // the script removed the engine
            return new ProcessResult(0, "[uninstall] Done.", string.Empty);
        };

        var run = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), new { reason = "retire device" });

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("engine_removed").GetBoolean());
    }
}

/// <summary>A restart that was asked for but not scheduled is said so, wherever it was asked for, and what the result already says is kept.</summary>
public class RestartWarningTests
{
    private static object ConfigurePayload(string when = "now") => new
    {
        provider = "auto",
        volumes = new[] { new { volume = "C:", protect = true } },
        restart = new { when, delay_seconds = 60 },
    };

    [Fact]
    public async Task Configure_WithARestartThatTheEngineDidNotSchedule_SucceedsWithAWarning()
    {
        using var env = new TestEnv();
        env.Engine.RestartSchedulable = false;

        var run = await HandlerRun.RunAsync(new ProtectionConfigureHandler(env.Runtime), ConfigurePayload());

        Assert.Equal("success", run.Status);
        Assert.Contains("restart_loop_guard", Assert.Single(run.Result.GetProperty("warnings").EnumerateArray()).GetString());
    }

    [Fact]
    public async Task TheEnginesOwnWarnings_AreKept_WhenTheRestartWarningIsAdded()
    {
        using var env = new TestEnv();
        env.Engine.ConfigureOverride = request => new ConfigureResult
        {
            Provider = "uwf",
            Applied = ["volume C: protected for the next session"],
            Warnings = ["fast startup could not be disabled"],
            NextSessionVerified = true,
            Restart = new RestartOutcome { Requested = request.Restart?.When ?? RestartWhen.None, DeferredReason = "restart_loop_guard" },
        };

        var run = await HandlerRun.RunAsync(new ProtectionConfigureHandler(env.Runtime), ConfigurePayload());

        JsonElement warnings = run.Result.GetProperty("warnings");
        Assert.Equal(2, warnings.GetArrayLength());
        Assert.Equal("fast startup could not be disabled", warnings[0].GetString());
        Assert.Contains("restart_loop_guard", warnings[1].GetString());
    }

    [Fact]
    public async Task Configure_WithoutARestart_HasNoRestartWarning_AndKeepsTheEnginesWarnings()
    {
        using var env = new TestEnv();
        env.Engine.ConfigureOverride = _ => new ConfigureResult { Provider = "uwf", Warnings = ["only the engine's own"], NextSessionVerified = true };

        var run = await HandlerRun.RunAsync(new ProtectionConfigureHandler(env.Runtime), ConfigurePayload("none"));

        Assert.Equal("success", run.Status);
        Assert.Equal(new[] { "only the engine's own" }, run.Result.GetProperty("warnings").EnumerateArray().Select(w => w.GetString()).ToArray());
    }

    [Fact]
    public async Task ARestartThatWasScheduled_HasNoWarning()
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new ProtectionConfigureHandler(env.Runtime), ConfigurePayload());

        Assert.Equal(0, run.Result.GetProperty("warnings").GetArrayLength());
    }

    [Fact]
    public async Task SetMode_WithARestartThatTheEngineDidNotSchedule_SucceedsWithAWarning()
    {
        using var env = new TestEnv();
        env.Engine.RestartSchedulable = false;

        var run = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen", restart = new { when = "now", delay_seconds = 30 } });

        Assert.Equal("success", run.Status);
        Assert.Contains("restart_loop_guard", Assert.Single(run.Result.GetProperty("warnings").EnumerateArray()).GetString());
    }

    [Fact]
    public async Task CancellingADirectWindow_WhoseRestartWasRefused_SaysSo()
    {
        using var h = new MaintenanceHarness(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Maintenance;
            e.Engine.Session = new FakeSession
            {
                Id = Envelopes.NewId(), Phase = MaintenancePhase.Executing, PriorMode = RequestedMode.Frozen,
                StartedAt = e.Clock.Now, DeadlineAt = e.Clock.Now.AddHours(1),
            };
        });
        h.Engine.RestartSchedulable = false;
        var handler = new ProtectionMaintenanceCancelHandler(h.Env.Runtime, h.Orchestrator);

        var run = await HandlerRun.RunAsync(handler, new { maintenance_id = h.Engine.Session!.Id, command_id = Envelopes.NewId() });

        Assert.Equal("success", run.Status);
        Assert.Contains("restart_loop_guard", run.Result.GetProperty("warnings")[0].GetString());
    }
}

/// <summary>The policy rule never treats an unknown as a match, and is refused when the signatures were not checked.</summary>
public class RuleAndPolicyHardeningTests
{
    private static object Rules(bool protect) => new
    {
        rules = new object[] { new { type = "workstation_protection", config = new { provider = "auto", volumes = new[] { new { volume = "C:", protect } } }, enforce = true } },
    };

    [Fact]
    public async Task AnOverlayThatTheDeviceDoesNotReport_IsNotACompliantOverlay()
    {
        using var env = new TestEnv(); // the simulated engine reports no overlay at all
        var rule = new EngineWorkstationProtectionRule(env.Runtime);
        JsonElement config = JsonSerializer.SerializeToElement(new
        {
            provider = "uwf",
            volumes = new[] { new { volume = "C:", protect = true } },
            overlay = new { type = "disk", max_size_mb = 4096 },
        });

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(config, enforce: false, CancellationToken.None);

        Assert.False(result.Compliant);
        Assert.Contains("overlay settings of the device are not known", result.Message);
    }

    [Fact]
    public async Task ARuleWithoutAnOverlay_IsStillCompliantWhenTheVolumesMatch()
    {
        using var env = new TestEnv();
        var rule = new EngineWorkstationProtectionRule(env.Runtime);
        JsonElement config = JsonSerializer.SerializeToElement(new { provider = "uwf", volumes = new[] { new { volume = "C:", protect = true } } });

        WorkstationProtectionRuleResult result = await rule.ApplyAsync(config, enforce: false, CancellationToken.None);

        Assert.True(result.Compliant, result.Message);
    }

    [Fact]
    public async Task WithTheSignatureBypassOn_TheWorkstationProtectionRule_IsRefused_AndTheEngineIsNeverAsked()
    {
        using var env = new TestEnv();
        var handler = new PolicyApplyHandler(new EngineWorkstationProtectionRule(env.Runtime), () => true);

        (string status, int exit, object? result) = await handler.ExecuteAsync(Envelopes.Make("apply_policy", Rules(protect: false)), CancellationToken.None);

        Assert.Equal("non_compliant", status);
        Assert.Equal(2, exit);
        JsonElement row = JsonSerializer.SerializeToElement(result).GetProperty("rules")[0];
        Assert.False(row.GetProperty("compliant").GetBoolean());
        Assert.Equal("unauthorized", row.GetProperty("error_code").GetString());
        Assert.Contains("DMS_SIGNATURE_BYPASS", row.GetProperty("message").GetString());
        Assert.DoesNotContain(env.Engine.Calls, call => call is "configure" or "get_status");
    }

    [Fact]
    public async Task WithTheSignatureBypassOn_TheOtherRulesAreNotAffected()
    {
        using var env = new TestEnv();
        var handler = new PolicyApplyHandler(new EngineWorkstationProtectionRule(env.Runtime), () => true);
        var envelope = Envelopes.Make("apply_policy", new
        {
            rules = new object[] { new { type = "uwf", config = new { ensure = "present", volume = "C:", dry_run = true }, enforce = true } },
        });

        (string status, _, object? result) = await handler.ExecuteAsync(envelope, CancellationToken.None);

        Assert.Equal("success", status);
        Assert.True(JsonSerializer.SerializeToElement(result).GetProperty("rules")[0].GetProperty("compliant").GetBoolean());
    }

    [Fact]
    public async Task WithoutTheBypass_TheRuleIsAppliedAsBefore()
    {
        using var env = new TestEnv();
        var handler = new PolicyApplyHandler(new EngineWorkstationProtectionRule(env.Runtime), () => false);

        (string status, _, _) = await handler.ExecuteAsync(Envelopes.Make("apply_policy", Rules(protect: true)), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(1, env.Engine.CountCalls("configure"));
    }
}
