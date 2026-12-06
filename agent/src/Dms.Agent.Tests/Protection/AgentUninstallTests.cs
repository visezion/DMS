using System.Diagnostics;
using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protection;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

internal sealed class FakeLauncher : ISelfUninstallLauncher
{
    public List<(string Script, string WorkDir)> Launched { get; } = [];

    public void Launch(string scriptPath, string workingDirectory) => Launched.Add((scriptPath, workingDirectory));
}

public class AgentUninstallTests
{
    private static object ConfirmedPayload(string? dataDir = null, string? installDir = null) => new Dictionary<string, object?>
    {
        ["admin_confirmed"] = true,
        ["admin_confirmed_at"] = DateTimeOffset.UtcNow.ToString("O"),
        ["admin_confirmation_nonce"] = "n-1",
        ["service_name"] = "DMSAgent",
        ["install_dir"] = installDir ?? @"C:\Program Files\DMS Agent",
        ["data_dir"] = dataDir,
    };

    private static async Task<(string Status, int Exit, JsonElement Result)> RunAsync(AgentUninstallHandler handler, object payload)
    {
        (string status, int exit, object? result) = await handler.ExecuteAsync(Envelopes.Make("uninstall_agent", payload), CancellationToken.None);
        return (status, exit, JsonSerializer.SerializeToElement(result));
    }

    private static (AgentUninstallHandler Handler, FakeLauncher Launcher) Create(TestEnv env)
    {
        var launcher = new FakeLauncher();
        return (new AgentUninstallHandler(env.Reports, launcher, env.Paths.ProgramData), launcher);
    }

    [Fact]
    public async Task Uninstall_IsRefusedWithStateConflict_WhileAVolumeIsProtectedInTheCurrentSession()
    {
        using var env = new TestEnv();
        (AgentUninstallHandler handler, FakeLauncher launcher) = Create(env);

        var run = await RunAsync(handler, ConfirmedPayload());

        Assert.Equal("failed", run.Status);
        Assert.Equal(1, run.Exit);
        Assert.Equal("state_conflict", run.Result.GetProperty("error_code").GetString());
        Assert.Equal("protected", run.Result.GetProperty("effective_state").GetString());
        Assert.Contains("reverted", run.Result.GetProperty("message").GetString());
        Assert.Empty(launcher.Launched); // no clean-up script was started ...
        Assert.False(Directory.Exists(Path.Combine(env.Paths.DmsDirectory, "SelfUninstall"))); // ... or even written
    }

    [Fact]
    public async Task Uninstall_IsRefusedForAPartiallyProtectedDevice_TooAndJustFromAVolumeFlag()
    {
        using var partial = new TestEnv(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport { Source = ReportSource.Engine, EffectiveState = EffectiveState.Partial },
        });
        (AgentUninstallHandler handler, FakeLauncher launcher) = Create(partial);
        Assert.Equal("state_conflict", (await RunAsync(handler, ConfirmedPayload())).Result.GetProperty("error_code").GetString());
        Assert.Empty(launcher.Launched);

        using var flagged = new TestEnv(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport
            {
                Source = ReportSource.Engine,
                EffectiveState = EffectiveState.Error,
                Volumes = [new VolumeReport { Volume = "C:", ProtectedCurrent = true }],
            },
        });
        (handler, launcher) = Create(flagged);
        Assert.Equal("state_conflict", (await RunAsync(handler, ConfirmedPayload())).Result.GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task Uninstall_ProceedsWhenTheDeviceIsThawedOrInMaintenance()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
        });
        (AgentUninstallHandler handler, FakeLauncher launcher) = Create(env);

        var run = await RunAsync(handler, ConfirmedPayload());

        Assert.Equal("success", run.Status);
        (string script, string workDir) = Assert.Single(launcher.Launched);
        Assert.True(File.Exists(script));
        Assert.Equal(Path.Combine(env.Paths.DmsDirectory, "SelfUninstall"), workDir);
        Assert.True(run.Result.GetProperty("engine_data_kept").GetBoolean());
    }

    [Fact]
    public async Task Uninstall_DoesNotBlockWhenTheStateCannotBeDetermined()
    {
        using var env = new TestEnv(e => e.ReportSource = new ScriptedReportSource
        {
            Handler = _ => new ProtectionReport { Source = ReportSource.AgentProbe, EffectiveState = EffectiveState.Unknown },
        });
        (AgentUninstallHandler handler, FakeLauncher launcher) = Create(env);

        var run = await RunAsync(handler, ConfirmedPayload());

        Assert.Equal("success", run.Status); // only positive evidence of protection refuses
        Assert.Single(launcher.Launched);
    }

    [Fact]
    public async Task Uninstall_StillRequiresTheAdminConfirmation_BeforeAnythingElse()
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        (AgentUninstallHandler handler, FakeLauncher launcher) = Create(env);

        var run = await RunAsync(handler, new { service_name = "DMSAgent" });

        Assert.Equal("failed", run.Status);
        Assert.Contains("admin_confirmed", run.Result.GetProperty("error").GetString());
        Assert.Empty(launcher.Launched);
    }

    [Theory]
    [InlineData("data-is-the-engine-data")]
    [InlineData("data-inside-the-engine-data")]
    [InlineData("install-is-the-engine-program")]
    [InlineData("install-inside-the-engine-program")]
    [InlineData("install-contains-the-engine-program")]
    [InlineData("install-inside-the-engine-data")]
    public async Task Uninstall_RefusesPathsThatIncludeTheEngine(string scenario)
    {
        using var env = new TestEnv(e => e.Engine.SessionThawed = true);
        var launcher = new FakeLauncher();
        var handler = new AgentUninstallHandler(env.Reports, launcher, env.Paths.ProgramData);
        // With a ProgramData override the handler derives the engine locations from it (everything stays inside the temp folder).
        string engineData = Path.Combine(env.Paths.ProgramData, "DMS", "Freeze");
        string engineProgram = Path.Combine(env.Paths.ProgramData, "Program Files", "DMS Freeze");
        (string?, string?) chosen = scenario switch
        {
            "data-is-the-engine-data" => (engineData, null),
            "data-inside-the-engine-data" => (Path.Combine(engineData, "state"), null),
            "install-is-the-engine-program" => (null, engineProgram),
            "install-inside-the-engine-program" => (null, Path.Combine(engineProgram, "bin")),
            "install-contains-the-engine-program" => (null, Path.GetDirectoryName(engineProgram)),
            _ => (null, Path.Combine(engineData, "secrets")),
        };
        string? data = chosen.Item1;
        string? install = chosen.Item2;

        var run = await RunAsync(handler, ConfirmedPayload(data, install));

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
        Assert.Empty(launcher.Launched);
        Assert.False(Directory.Exists(Path.Combine(env.Paths.DmsDirectory, "SelfUninstall")));
    }

    [Fact]
    public void TheScript_NeverDeletesTheFreezeDirectory_NorTheWholeDataDirectory()
    {
        const string data = @"C:\ProgramData\DMS";
        const string install = @"C:\Program Files\DMS Agent";
        string work = Path.Combine(data, "SelfUninstall");
        string script = AgentUninstallScript.Build("DMSAgent", install, data, Path.Combine(work, "uninstall-agent.log"), Path.Combine(work, "u.cmd"), work);

        string[] lines = script.Split(["\r\n", "\n"], StringSplitOptions.None);
        // No command mentions the engine's directory at all ...
        Assert.DoesNotContain(lines, line => line.Contains("Freeze", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain("DMS Freeze", script, StringComparison.OrdinalIgnoreCase);
        // ... and the data directory itself is never removed recursively (the old script ran: rmdir /s /q "<data dir>").
        Assert.DoesNotContain(lines, line => line.StartsWith($"rmdir /s /q \"{data}\"", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(lines, line => line.Contains($"rmdir /s /q \"{data}\" ", StringComparison.OrdinalIgnoreCase));
        // The recursive removals name individual agent-owned directories only.
        string[] recursive = lines.Where(l => l.Contains("rmdir /s /q", StringComparison.OrdinalIgnoreCase)).ToArray();
        Assert.Contains(recursive, l => l.Contains(install));
        Assert.All(
            recursive.Where(l => !l.Contains(install) && !l.Contains(work)),
            l => Assert.Contains(AgentUninstallScript.AgentDataDirectories, name => l.Contains($"{data}\\{name}\"", StringComparison.OrdinalIgnoreCase)));
        Assert.DoesNotContain("Freeze", AgentUninstallScript.AgentDataDirectories);
        // The non-recursive removal only succeeds on an empty directory.
        Assert.Contains(lines, l => l.StartsWith($"rmdir \"{data}\"", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public void TheDataCleanup_RunForReal_RemovesTheAgentsContent_AndLeavesTheEnginesDataAlone()
    {
        string root = Path.Combine(Path.GetTempPath(), "dms-uninstall-tests", Guid.NewGuid().ToString("N"));
        string data = Path.Combine(root, "ProgramData", "DMS");
        string logDir = Path.Combine(root, "log");
        try
        {
            Directory.CreateDirectory(logDir);
            foreach (string dir in new[] { "Freeze\\secrets", "Freeze\\state", "Telemetry", "Security\\backup", "Agent\\state\\maintenance", "Diagnostics", "Restore", "Packages\\staging", "Other\\keep" })
            {
                Directory.CreateDirectory(Path.Combine(data, dir));
            }

            foreach (string file in new[] { "Freeze\\secrets\\recovery.bin", "Freeze\\state\\state.a.json", "Telemetry\\behavior-spool.json", "Security\\integrity-manifest.json", "Agent\\state\\maintenance\\active.json", "Other\\keep\\x.txt", "device-id.txt", "enrollment-token.txt", "api-base-url.txt" })
            {
                File.WriteAllText(Path.Combine(data, file), "content");
            }

            RunCleanupScript(data, Path.Combine(logDir, "cleanup.log"), Path.Combine(root, "cleanup.cmd"));

            // The engine's data is untouched, including everything below it.
            Assert.True(File.Exists(Path.Combine(data, "Freeze", "secrets", "recovery.bin")));
            Assert.True(File.Exists(Path.Combine(data, "Freeze", "state", "state.a.json")));
            // A directory the agent does not know is kept.
            Assert.True(File.Exists(Path.Combine(data, "Other", "keep", "x.txt")));
            // The agent's own directories and the files at the top level are gone.
            foreach (string gone in new[] { "Telemetry", "Security", "Agent", "Diagnostics", "Restore", "Packages" })
            {
                Assert.False(Directory.Exists(Path.Combine(data, gone)), $"{gone} should have been removed");
            }

            Assert.Empty(Directory.EnumerateFiles(data));
            // The data directory stays because something else still lives in it.
            Assert.True(Directory.Exists(data));
        }
        finally
        {
            TryDelete(root);
        }
    }

    [Fact]
    public void TheDataCleanup_RemovesTheDataDirectoryItself_WhenNothingElseLivesInIt()
    {
        string root = Path.Combine(Path.GetTempPath(), "dms-uninstall-tests", Guid.NewGuid().ToString("N"));
        string data = Path.Combine(root, "ProgramData", "DMS");
        try
        {
            Directory.CreateDirectory(Path.Combine(root, "log"));
            Directory.CreateDirectory(Path.Combine(data, "Telemetry"));
            File.WriteAllText(Path.Combine(data, "Telemetry", "a.json"), "x");
            File.WriteAllText(Path.Combine(data, "device-id.txt"), "x");

            RunCleanupScript(data, Path.Combine(root, "log", "cleanup.log"), Path.Combine(root, "cleanup.cmd"));

            Assert.False(Directory.Exists(data));
        }
        finally
        {
            TryDelete(root);
        }
    }

    [Theory]
    [InlineData(false)]
    [InlineData(true)]
    public void TheFinalCleanup_RunForReal_RemovesTheWorkFolderEvenThoughTheScriptRunsInsideIt(bool somethingElseLivesInTheDataDirectory)
    {
        string root = Path.Combine(Path.GetTempPath(), "dms-uninstall-tests", Guid.NewGuid().ToString("N"));
        string data = Path.Combine(root, "ProgramData", "DMS");
        string work = Path.Combine(data, "SelfUninstall");
        string script = Path.Combine(work, "uninstall-agent-test.cmd");
        try
        {
            Directory.CreateDirectory(work);
            File.WriteAllText(Path.Combine(work, "uninstall-agent.log"), "log");
            if (somethingElseLivesInTheDataDirectory)
            {
                Directory.CreateDirectory(Path.Combine(data, "Freeze", "secrets"));
                File.WriteAllText(Path.Combine(data, "Freeze", "secrets", "recovery.bin"), "keep");
            }

            File.WriteAllText(script, string.Join(Environment.NewLine, ["@echo off", .. AgentUninstallScript.BuildFinalCleanupLines(data, script, work)]));
            // The deployed script is started with its work folder as the current directory: so is this one.
            using var process = Process.Start(new ProcessStartInfo("cmd.exe", $"/c \"{script}\"") { CreateNoWindow = true, UseShellExecute = false, WorkingDirectory = work })!;
            Assert.True(process.WaitForExit(30_000), "the clean-up script did not finish");

            Assert.False(Directory.Exists(work), "the work folder (script and log) should be gone");
            Assert.Equal(somethingElseLivesInTheDataDirectory, Directory.Exists(data)); // only an empty data directory is removed
            if (somethingElseLivesInTheDataDirectory)
            {
                Assert.True(File.Exists(Path.Combine(data, "Freeze", "secrets", "recovery.bin")));
            }
        }
        finally
        {
            TryDelete(root);
        }
    }

    [Fact]
    public void TheWholeScript_StartsByWaitingForTheJobResultToBePosted_ThenRemovesTheServiceAndTheInstallFolder_ThenTheAgentsData()
    {
        const string data = @"C:\ProgramData\DMS";
        string work = Path.Combine(data, "SelfUninstall");
        string script = AgentUninstallScript.Build("DMSAgent", @"C:\Program Files\DMS Agent", data, Path.Combine(work, "u.log"), Path.Combine(work, "u.cmd"), work);

        string[] lines = script.Split(["\r\n", "\n"], StringSplitOptions.None);

        int wait = Array.FindIndex(lines, l => l.StartsWith("timeout /t 8", StringComparison.Ordinal));
        int stop = Array.FindIndex(lines, l => l.StartsWith("sc stop", StringComparison.Ordinal));
        int delete = Array.FindIndex(lines, l => l.StartsWith("sc delete", StringComparison.Ordinal));
        int install = Array.FindIndex(lines, l => l.StartsWith(@"rmdir /s /q ""C:\Program Files\DMS Agent""", StringComparison.Ordinal));
        int telemetry = Array.FindIndex(lines, l => l.Contains(@"\Telemetry""", StringComparison.Ordinal));
        int leaveWorkFolder = Array.FindIndex(lines, l => l.StartsWith("cd /d", StringComparison.Ordinal));
        int removeWorkFolder = Array.FindIndex(lines, l => l.StartsWith("(goto) 2>nul", StringComparison.Ordinal) && l.Contains(@"rmdir /s /q """ + work + @"""", StringComparison.Ordinal));
        Assert.True(wait >= 0 && wait < stop && stop < delete && delete < install && install < telemetry && telemetry < leaveWorkFolder && leaveWorkFolder < removeWorkFolder,
            "unexpected order of the clean-up steps:" + Environment.NewLine + script);
        // Nothing may follow the line that ends the batch run and removes the script: cmd stops reading a script whose file is gone.
        Assert.StartsWith("(goto) 2>nul", lines[^1]);
    }

    /// <summary>Runs only the data clean-up part of the uninstall script, with cmd.exe, against a temp folder (never the service steps).</summary>
    private static void RunCleanupScript(string dataDir, string logPath, string scriptPath)
    {
        string[] lines = ["@echo off", .. AgentUninstallScript.BuildDataCleanupLines(dataDir, logPath), "exit /b 0"];
        File.WriteAllText(scriptPath, string.Join(Environment.NewLine, lines));
        using var process = Process.Start(new ProcessStartInfo("cmd.exe", $"/c \"{scriptPath}\"") { CreateNoWindow = true, UseShellExecute = false })!;
        Assert.True(process.WaitForExit(30_000), "the clean-up script did not finish");
    }

    private static void TryDelete(string path)
    {
        try
        {
            if (Directory.Exists(path))
            {
                Directory.Delete(path, recursive: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }
}
