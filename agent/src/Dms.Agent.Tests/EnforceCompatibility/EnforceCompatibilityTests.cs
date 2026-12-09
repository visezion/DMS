using Xunit;
using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Lockdown;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Transport;
using Dms.Agent.Updater;
using Dms.Agent.Tests.Lockdown;

namespace Dms.Agent.Tests.EnforceCompatibility;

/// <summary>
/// Under an enforced App Control policy every PowerShell script that is not allowed by the policy, every <c>-Command</c> and every
/// <c>-EncodedCommand</c> runs in ConstrainedLanguage (docs/strategy/APP_CONTROL_LOCKDOWN.md section 15). These tests keep new code from
/// reintroducing inline PowerShell and keep the list of remaining PowerShell users explicit.
/// </summary>
public sealed class EnforceCompatibilityScanTests
{
    /// <summary>
    /// Production files that may start powershell.exe, with the reason. Adding a file here is a deliberate decision: say whether the script is
    /// FullLanguage-dependent and how it is allowed (shipped script folder) or why ConstrainedLanguage is tolerated (cmdlets and casts only).
    /// </summary>
    private static readonly Dictionary<string, string> PowerShellUsers = new(StringComparer.OrdinalIgnoreCase)
    {
        ["Dms.Agent.Core/Lockdown/AppControlPlatform.cs"] = "path of powershell.exe for the SHIPPED scripts Compile-CIPolicy.ps1 / Refresh-CIPolicy.ps1 (cmdlets only; scripts folder allowed by path rule)",
        ["Dms.Agent.Core/Protection/Platform/ProtectionPlatform.cs"] = "path of powershell.exe for the engine install/uninstall scripts (extracted into Program Files\\DMS Agent\\engine-staging: path-allowed, FullLanguage)",
        ["Dms.Agent.Core/Jobs/Handlers/SnapshotHandlers.cs"] = "generated temp .ps1 (restore points, cmdlets and casts only): ConstrainedLanguage-tolerant, verify in lab",
        ["Dms.Agent.Core/Jobs/Handlers/PolicyApplyHandler.cs"] = "scheduled-task wrapper of policy run_command (admin-supplied command text, not agent logic)",
        ["Dms.Agent.Core/Runtime/StartupRestoreApplier.cs"] = "restore steps with shell=powershell (admin-supplied script text, not agent logic)",
        ["Dms.Agent.Core/Runtime/AgentTamperProtection.cs"] = "fallback watchdog script in a development layout only (production uses Dms.Agent.Updater.exe --watchdog)",
        ["Dms.Agent.Core/Transport/WindowsExtendedTelemetryCollector.cs"] = "FullLanguage-dependent telemetry script, run from the shipped scripts folder (hash-verified; ProgramData copy only as dev fallback)",
        ["Dms.Agent.Core/Jobs/Handlers/ProcessRunner.cs"] = "classification of admin-supplied run_command text (no PowerShell started by agent logic)",
        ["Dms.Agent.Core/Imaging/ImagingRuntime.cs"] = "image capture prep task (generated .ps1 in \\DMSRecovery\\prep, FullLanguage): reference PC only (Native Protection refused); a PC with App Control lockdown must leave lockdown before capture (runbook), since the script uninstalls the agent and then runs sysprep",
        ["Dms.Agent.Core/Printing/SystemPrintPlatform.cs"] = "path of powershell.exe for the SHIPPED script dms-printing.ps1 (-File, JSON on stdin, cmdlets and casts only; scripts folder allowed by path rule)",
        ["Dms.Agent.GuiInstaller/InstallerRunner.cs"] = "install-time only: runs installer\\windows-service-install.ps1 from the release zip before the agent (and any policy path rule) exists",
    };

    private static readonly string[] ScannedProjects = ["Dms.Agent.Core", "Dms.Agent.Service", "Dms.Agent.GuiInstaller", "Dms.Agent.Updater"];

    private static string SourceRoot()
    {
        for (DirectoryInfo? dir = new(AppContext.BaseDirectory); dir is not null; dir = dir.Parent)
        {
            if (Directory.Exists(Path.Combine(dir.FullName, "Dms.Agent.Core")) && Directory.Exists(Path.Combine(dir.FullName, "Dms.Agent.Tests")))
            {
                return dir.FullName;
            }
        }

        throw new DirectoryNotFoundException("agent source root not found");
    }

    private static IEnumerable<(string Relative, string[] Lines)> ProductionFiles()
    {
        string root = SourceRoot();
        foreach (string project in ScannedProjects)
        {
            string folder = Path.Combine(root, project);
            if (!Directory.Exists(folder))
            {
                continue;
            }

            foreach (string file in Directory.EnumerateFiles(folder, "*.cs", SearchOption.AllDirectories))
            {
                string relative = Path.GetRelativePath(root, file).Replace('\\', '/');
                if (relative.Contains("/obj/") || relative.Contains("/bin/"))
                {
                    continue;
                }

                yield return (relative, File.ReadAllLines(file));
            }
        }
    }

    private static bool IsComment(string line) => line.TrimStart().StartsWith("//", StringComparison.Ordinal);

    [Fact]
    public void NoProductionCode_UsesEncodedCommand_OrInlinePowerShellCommand()
    {
        var offenders = new List<string>();
        var inline = new Regex(@"(?i)EncodedCommand|""-ec""|""-enc""|\s-Command\b|""-Command""");
        foreach ((string relative, string[] lines) in ProductionFiles())
        {
            for (int i = 0; i < lines.Length; i++)
            {
                if (!IsComment(lines[i]) && inline.IsMatch(lines[i]) && !relative.EndsWith("WindowsExtendedTelemetryCollector.cs", StringComparison.Ordinal))
                {
                    offenders.Add($"{relative}:{i + 1}: {lines[i].Trim()}");
                }
            }
        }

        Assert.True(offenders.Count == 0,
            "Inline PowerShell (-Command / -EncodedCommand) is ConstrainedLanguage under an enforced App Control policy. Use C#, or a shipped script file (ShippedScripts):\n" + string.Join("\n", offenders));
    }

    [Fact]
    public void OtherScriptHosts_AreNeverStarted()
    {
        var host = new Regex(@"""(?:[^""]*[\\/])?(cscript|wscript|mshta|pwsh|cmstp|wmic)(\.exe)?""", RegexOptions.IgnoreCase);
        var offenders = new List<string>();
        foreach ((string relative, string[] lines) in ProductionFiles())
        {
            if (relative.EndsWith("AppControlPolicyBuilder.cs", StringComparison.Ordinal) || relative.EndsWith("ProcessRunner.cs", StringComparison.Ordinal))
            {
                continue; // the first lists them to BLOCK them; the second only classifies admin-supplied commands
            }

            for (int i = 0; i < lines.Length; i++)
            {
                if (!IsComment(lines[i]) && host.IsMatch(lines[i]))
                {
                    offenders.Add($"{relative}:{i + 1}: {lines[i].Trim()}");
                }
            }
        }

        Assert.True(offenders.Count == 0, "Script hosts other than a shipped powershell.exe script are not allowed:\n" + string.Join("\n", offenders));
    }

    [Fact]
    public void PowerShellExe_IsStartedOnlyFromTheAllowList_AndTheListHasNoStaleEntries()
    {
        var users = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach ((string relative, string[] lines) in ProductionFiles())
        {
            if (relative.EndsWith("AppControlPolicyBuilder.cs", StringComparison.Ordinal))
            {
                continue; // lists powershell.exe among the binaries a policy may block
            }

            if (lines.Any(l => !IsComment(l) && l.Contains("powershell.exe", StringComparison.OrdinalIgnoreCase)))
            {
                users.Add(relative);
            }
        }

        string[] unlisted = users.Where(u => !PowerShellUsers.ContainsKey(u)).ToArray();
        Assert.True(unlisted.Length == 0,
            "New powershell.exe user(s): " + string.Join(", ", unlisted) + ". Replace with C#, or add to the allow-list in EnforceCompatibilityTests with the CLM analysis (docs/strategy/APP_CONTROL_LOCKDOWN.md).");
        string[] stale = PowerShellUsers.Keys.Where(k => !users.Contains(k)).ToArray();
        Assert.True(stale.Length == 0, "Stale allow-list entries (no longer use powershell.exe): " + string.Join(", ", stale));
    }

    [Fact]
    public void TheShippedScripts_AreCmdletOnly_NoMethodCallsOrAddType()
    {
        foreach (ShippedScript script in new[] { DmsScripts.CompileCiPolicy, DmsScripts.RefreshCiPolicy, Dms.Agent.Core.Printing.PrintingScripts.Script })
        {
            Assert.DoesNotMatch(@"(?i)Add-Type|New-Object|\[[A-Za-z.]+\]::|\.\w+\(", script.Content);
        }
    }
}

public sealed class ShippedScriptsTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-scripts-" + Guid.NewGuid().ToString("N"));

    public void Dispose()
    {
        try { Directory.Delete(_dir, true); } catch (IOException) { }
    }

    [Fact]
    public void Ensure_WritesTheScript_AndTheFileMatchesTheShippedHash()
    {
        var store = new ShippedScripts(_dir);

        string path = store.Ensure(DmsScripts.CompileCiPolicy);

        Assert.Equal(Path.Combine(_dir, "Compile-CIPolicy.ps1"), path);
        Assert.True(ShippedScripts.Matches(path, DmsScripts.CompileCiPolicy));
    }

    [Fact]
    public void Ensure_RepairsATamperedScript_BeforeItIsRun()
    {
        var store = new ShippedScripts(_dir);
        string path = store.Ensure(DmsScripts.CompileCiPolicy);
        File.AppendAllText(path, "\r\nRemove-Item C:\\ -Recurse");
        Assert.False(ShippedScripts.Matches(path, DmsScripts.CompileCiPolicy));

        store.Ensure(DmsScripts.CompileCiPolicy);

        Assert.True(ShippedScripts.Matches(path, DmsScripts.CompileCiPolicy));
        Assert.DoesNotContain("Remove-Item", File.ReadAllText(path));
    }

    [Fact]
    public void Ensure_RefusesWhenTheFileCannotBeRepaired()
    {
        Directory.CreateDirectory(Path.Combine(_dir, "Compile-CIPolicy.ps1")); // a folder where the script must be: it can neither match nor be written

        Assert.ThrowsAny<Exception>(() => new ShippedScripts(_dir).Ensure(DmsScripts.CompileCiPolicy));
    }

    [Theory]
    [InlineData("..\\evil.ps1")]
    [InlineData("a/b.ps1")]
    [InlineData("x.exe")]
    public void Ensure_RejectsNamesThatLeaveTheFolderOrAreNotScripts(string name)
    {
        Assert.Throws<InvalidOperationException>(() => new ShippedScripts(_dir).Ensure(new ShippedScript(name, "x")));
    }

    [Fact]
    public void FileArguments_UsesFile_NeverACommand_AndRejectsQuotesInValues()
    {
        string args = ShippedScripts.FileArguments(@"C:\Program Files\DMS Agent\scripts\a.ps1", ("XmlPath", @"C:\x y\p.xml"));

        Assert.Contains("-File \"C:\\Program Files\\DMS Agent\\scripts\\a.ps1\"", args);
        Assert.Contains("-XmlPath \"C:\\x y\\p.xml\"", args);
        Assert.DoesNotContain("-Command", args);
        Assert.DoesNotContain("-EncodedCommand", args);
        Assert.Throws<InvalidOperationException>(() => ShippedScripts.FileArguments("a.ps1", ("XmlPath", "a\" -Command \"b")));
    }

    [Fact]
    public async Task PolicyCompiler_RunsTheShippedScriptFile_NotAnEncodedCommand()
    {
        using var lab = new LockdownLab();
        string cip = Path.Combine(lab.Root, "out.cip");
        lab.Executor.Handler = (_, _) =>
        {
            File.WriteAllText(cip, "x");
            return (0, string.Empty, string.Empty);
        };
        var compiler = new PowerShellPolicyCompiler(lab.Executor, lab.Paths);

        (bool ok, string _) = await compiler.CompileAsync(Path.Combine(lab.Root, "in.xml"), cip, default);

        Assert.True(ok);
        var call = Assert.Single(lab.Executor.Calls);
        Assert.Contains("-File", call.Args);
        Assert.DoesNotContain("EncodedCommand", call.Args);
        Assert.Contains(Path.Combine("DMS Agent", "scripts", "Compile-CIPolicy.ps1"), call.Args);
        Assert.True(ShippedScripts.Matches(Path.Combine(lab.Paths.ScriptsDirectory, "Compile-CIPolicy.ps1"), DmsScripts.CompileCiPolicy));
    }

    [Fact]
    public async Task PolicyCompiler_MapsExit3ToCompilerUnavailable()
    {
        using var lab = new LockdownLab();
        lab.Executor.Handler = (_, _) => (3, string.Empty, "missing");

        (bool ok, string message) = await new PowerShellPolicyCompiler(lab.Executor, lab.Paths).CompileAsync("a.xml", Path.Combine(lab.Root, "none.cip"), default);

        Assert.False(ok);
        Assert.StartsWith("compiler_unavailable", message);
    }

    [Fact]
    public void TheBasePolicyPathRule_CoversTheScriptsFolder()
    {
        var paths = new AppControlPaths(@"C:\Windows", @"C:\Windows\System32", @"C:\Program Files", @"C:\state", @"C:\work");

        Assert.Contains(paths.DefaultDmsPaths, rule => rule.EndsWith(@"DMS Agent\*", StringComparison.OrdinalIgnoreCase)
            && paths.ScriptsDirectory.StartsWith(rule[..^1], StringComparison.OrdinalIgnoreCase));
    }
}

public sealed class InventoryWithoutPowerShellTests
{
    private sealed class FakeHardware : IHardwareIdentitySource
    {
        public Exception? Throw { get; init; }

        public HardwareIdentity Read() => Throw is null ? new HardwareIdentity("ACME", "Model X", "SN123", "BIOS 1.2", true) : throw Throw;
    }

    [Fact]
    public async Task DeviceIdentity_ComesFromTheHardwareSource()
    {
        IHardwareIdentitySource original = DeviceInventoryCollector.HardwareSource;
        try
        {
            DeviceInventoryCollector.HardwareSource = new FakeHardware();

            var identity = await DeviceInventoryCollector.GetDeviceIdentityAsync(default);

            Assert.Equal("ACME", identity["manufacturer"]);
            Assert.Equal("Model X", identity["model"]);
            Assert.Equal("SN123", identity["serial_number"]);
            Assert.Equal("BIOS 1.2", identity["bios_uefi_version"]);
            Assert.Equal(true, identity["domain_joined"]);
        }
        finally
        {
            DeviceInventoryCollector.HardwareSource = original;
        }
    }

    [Fact]
    public async Task DeviceIdentity_SurvivesAFailingSource()
    {
        IHardwareIdentitySource original = DeviceInventoryCollector.HardwareSource;
        try
        {
            DeviceInventoryCollector.HardwareSource = new FakeHardware { Throw = new InvalidOperationException("wmi down") };

            var identity = await DeviceInventoryCollector.GetDeviceIdentityAsync(default);

            Assert.Equal(string.Empty, identity["serial_number"]);
            Assert.Equal(Environment.MachineName, identity["hostname"]);
        }
        finally
        {
            DeviceInventoryCollector.HardwareSource = original;
        }
    }
}

public sealed class UpdaterEngineTests : IDisposable
{
    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-updater-" + Guid.NewGuid().ToString("N"));
    private DateTimeOffset _now = new(2026, 12, 1, 8, 0, 0, TimeSpan.Zero);

    private sealed class FakeServices(params string[] existing) : IServiceControl
    {
        public List<string> Log { get; } = [];
        public Action<string>? OnStart { get; set; }

        public bool Exists(string name) => existing.Contains(name);

        public void Stop(string name, TimeSpan timeout) => Log.Add("stop:" + name);

        public void Start(string name, TimeSpan timeout)
        {
            Log.Add("start:" + name);
            OnStart?.Invoke(name);
        }
    }

    public void Dispose()
    {
        try { Directory.Delete(_root, true); } catch (IOException) { }
    }

    private (UpdatePlan Plan, string Install, string Source) Setup()
    {
        string install = Path.Combine(_root, "install");
        string source = Path.Combine(_root, "source");
        Directory.CreateDirectory(Path.Combine(install, "sub"));
        Directory.CreateDirectory(source);
        File.WriteAllText(Path.Combine(install, "Dms.Agent.Service.exe"), "old");
        File.WriteAllText(Path.Combine(install, "sub", "keep.txt"), "keep");
        File.WriteAllText(Path.Combine(source, "Dms.Agent.Service.exe"), "new");
        var plan = new UpdatePlan
        {
            PendingId = "p1",
            InstallDirectory = install,
            SourceDirectory = source,
            BackupDirectory = Path.Combine(_root, "previous"),
            HealthPath = Path.Combine(_root, "health.json"),
            ResultPath = Path.Combine(_root, "result.json"),
            RollbackWindowMinutes = 3,
            ServiceNames = ["DMSAgent", "DMS Agent"],
        };
        return (plan, install, source);
    }

    private UpdaterEngine Engine(FakeServices services) => new(services, () => _now, span => _now += span)
    {
        PollInterval = TimeSpan.FromSeconds(5),
        StartDelay = TimeSpan.Zero,
    };

    private static string Status(UpdatePlan plan) => JsonDocument.Parse(File.ReadAllText(plan.ResultPath)).RootElement.GetProperty("status").GetString()!;

    [Fact]
    public void WhenTheNewVersionChecksIn_TheUpdateIsCommitted_AndTheBackupHoldsTheOldFiles()
    {
        var (plan, install, _) = Setup();
        var services = new FakeServices("DMSAgent") { OnStart = _ => File.WriteAllText(plan.HealthPath, "{\"pending_id\":\"p1\"}") };

        string status = Engine(services).Run(plan);

        Assert.Equal("committed", status);
        Assert.Equal("committed", Status(plan));
        Assert.Equal("new", File.ReadAllText(Path.Combine(install, "Dms.Agent.Service.exe")));
        Assert.Equal("old", File.ReadAllText(Path.Combine(plan.BackupDirectory, "Dms.Agent.Service.exe")));
        Assert.Equal("keep", File.ReadAllText(Path.Combine(install, "sub", "keep.txt")));
        Assert.Equal(["stop:DMSAgent", "start:DMSAgent"], services.Log);
    }

    [Fact]
    public void WhenTheNewVersionNeverChecksIn_TheOldVersionIsRestored()
    {
        var (plan, install, _) = Setup();
        var services = new FakeServices("DMSAgent");

        string status = Engine(services).Run(plan);

        Assert.Equal("rolled_back", status);
        Assert.Equal("rolled_back", Status(plan));
        Assert.Equal("old", File.ReadAllText(Path.Combine(install, "Dms.Agent.Service.exe")));
        Assert.Contains("did not check in", File.ReadAllText(plan.ResultPath));
        Assert.True(_now >= new DateTimeOffset(2026, 12, 1, 8, 3, 0, TimeSpan.Zero)); // waited the whole window (clamped to 3 minutes minimum)
    }

    [Fact]
    public void AHealthFileOfAnotherUpdate_DoesNotCommit()
    {
        var (plan, _, _) = Setup();
        var services = new FakeServices("DMSAgent") { OnStart = _ => File.WriteAllText(plan.HealthPath, "{\"pending_id\":\"other\"}") };

        Assert.Equal("rolled_back", Engine(services).Run(plan));
    }

    [Fact]
    public void TheLegacyServiceName_IsUsedWhenOnlyItExists()
    {
        var (plan, _, _) = Setup();
        var services = new FakeServices("DMS Agent") { OnStart = _ => File.WriteAllText(plan.HealthPath, "{\"pending_id\":\"p1\"}") };

        Engine(services).Run(plan);

        Assert.Contains("start:DMS Agent", services.Log);
    }

    [Fact]
    public void ARollbackThatFails_IsReported()
    {
        var (plan, install, _) = Setup();
        var services = new FakeServices("DMSAgent");
        int starts = 0;
        services.OnStart = _ =>
        {
            if (++starts == 2)
            {
                throw new InvalidOperationException("cannot start");
            }
        };

        string status = Engine(services).Run(plan);

        Assert.Equal("rollback_failed", status);
        Assert.Equal("rollback_failed", Status(plan));
        Assert.True(Directory.Exists(install));
    }

    [Fact]
    public void ALockedFile_IsRenamedAside_AndTheNewFileIsPlaced()
    {
        var (plan, install, _) = Setup();
        string target = Path.Combine(install, "Dms.Agent.Service.exe");
        using (new FileStream(target, FileMode.Open, FileAccess.Read, FileShare.Read | FileShare.Delete))
        {
            UpdaterEngine.CopyTree(plan.SourceDirectory, install);
        }

        Assert.Equal("new", File.ReadAllText(target));
        Assert.Single(Directory.GetFiles(install, "*.old-*"));
        UpdaterEngine.CleanupOldFiles(install);
        Assert.Empty(Directory.GetFiles(install, "*.old-*"));
    }

    [Fact]
    public void ThePlanContract_MatchesWhatTheAgentWrites()
    {
        var core = new AgentUpdatePlan
        {
            PendingId = "abc",
            InstallDirectory = @"C:\Program Files\DMS Agent",
            SourceDirectory = @"C:\ProgramData\DMS\Updates\1\agent",
            BackupDirectory = @"C:\ProgramData\DMS\Updates\previous",
            HealthPath = @"C:\ProgramData\DMS\Updates\update-health.json",
            ResultPath = @"C:\ProgramData\DMS\Updates\update-result.json",
            RollbackWindowMinutes = 9999,
        };

        UpdatePlan? parsed = UpdatePlan.Parse(UpdatePlanFile.From(core).ToJson());

        Assert.NotNull(parsed);
        Assert.Equal("abc", parsed!.PendingId);
        Assert.Equal(core.InstallDirectory, parsed.InstallDirectory);
        Assert.Equal(core.SourceDirectory, parsed.SourceDirectory);
        Assert.Equal(core.ResultPath, parsed.ResultPath);
        Assert.Equal(60, parsed.RollbackWindowMinutes);
        Assert.Equal(["DMSAgent", "DMS Agent"], parsed.ServiceNames);
    }

    [Fact]
    public void AnIncompleteOrBrokenPlan_IsRefused()
    {
        Assert.Null(UpdatePlan.Parse("{}"));
        Assert.Null(UpdatePlan.Parse("not json"));
    }

    [Fact]
    public void TheWatchdog_StartsTheFirstExistingService_AndIgnoresMissingOnes()
    {
        var services = new FakeServices("DMS Agent");

        Assert.Equal(0, Watchdog.Run(services, ["DMSAgent", "DMS Agent"]));
        Assert.Equal(["start:DMS Agent"], services.Log);

        var none = new FakeServices();
        Assert.Equal(0, Watchdog.Run(none, ["DMSAgent"]));
        Assert.Empty(none.Log);
    }
}
