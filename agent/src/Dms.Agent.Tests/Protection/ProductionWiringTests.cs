using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Platform;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// What the production wiring is made of, and the Win32 declarations that no fake can check. Everything here only reads: nothing is shown on a
/// screen, nobody is signed out, no process is started, and no machine setting is changed.
/// </summary>
public class ProductionWiringTests
{
    [Fact]
    public void TheDefaultRuntime_IsMadeOfTheRealServices_NotOfFakes()
    {
        var paths = new ProtectionPaths(@"C:\ProgramData", @"C:\Program Files", @"C:\Windows\System32");
        var logger = new CapturingLogger();

        ProtectionRuntime runtime = ProtectionRuntime.CreateDefault(logger, paths);

        Assert.IsType<FreezeEngineClient>(runtime.Engine);
        Assert.IsType<SystemProcessRunner>(runtime.Processes);
        Assert.IsType<WtsApi>(runtime.Wts);
        Assert.IsType<UdpSender>(runtime.Udp);
        Assert.IsType<ArtifactDownloader>(runtime.Downloader);
        Assert.IsType<RedactingProtectionLogger>(runtime.Log); // whatever the host logs passes the secret redactor
        Assert.Same(paths, runtime.Paths);
        Assert.NotNull(runtime.Reports);
        Assert.NotNull(runtime.HardenDirectory); // the state directories get the owner-only ACL
        Assert.Equal(@"C:\ProgramData\DMS\Agent\state\commands\journal.json", runtime.Journal.FilePath);
    }

    [Fact]
    public async Task TheDefaultRuntime_NeverLetsASecretReachTheHostLogger()
    {
        const string secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";
        var host = new CapturingLogger();
        ProtectionRuntime runtime = ProtectionRuntime.CreateDefault(host);

        runtime.Log.Info($"report {{\"secret_b64\":\"{secret}\"}}");
        runtime.Log.Warning($"password_hash={secret}");
        await Task.CompletedTask;

        Assert.DoesNotContain(secret, host.Text);
        Assert.Equal(2, host.Lines.Count);
    }

    [Fact]
    public void ThePathsOfThisMachine_AreWhereTheEngineAndTheAgentKeepTheirData()
    {
        ProtectionPaths paths = ProtectionPaths.FromEnvironment();

        Assert.EndsWith(Path.Combine("DMS", "Freeze"), paths.EngineDataDirectory);
        Assert.EndsWith(Path.Combine("DMS", "Agent", "state"), paths.AgentStateDirectory);
        Assert.EndsWith(Path.Combine("DMS Freeze"), paths.EngineInstallDirectory);
        Assert.EndsWith("shutdown.exe", paths.ShutdownExe);
        Assert.EndsWith("powershell.exe", paths.PowerShellExe);
        Assert.NotEqual(paths.EngineDataDirectory, paths.AgentStateDirectory);
        Assert.False(paths.AgentStateDirectory.StartsWith(paths.EngineDataDirectory, StringComparison.OrdinalIgnoreCase)); // the agent never writes into the engine's data
    }

    [Fact]
    public void TheTerminalServicesDeclarations_WorkAgainstTheRealApi_ForReading()
    {
        IReadOnlyList<WtsSession> sessions = new WtsApi().EnumerateSessions(); // WTSEnumerateSessions, WTSQuerySessionInformation, WTSFreeMemory

        Assert.NotEmpty(sessions); // at least the services session
        Assert.All(sessions, session =>
        {
            Assert.True(session.SessionId >= 0);
            Assert.True(Enum.IsDefined(session.State));
        });
        Assert.Equal(sessions.Count, sessions.Select(s => s.SessionId).Distinct().Count());
    }

    [Fact]
    public void ThePipeCheck_SaysNoForAPipeThatDoesNotExist_AndDoesNotWaitForIt()
    {
        var clock = System.Diagnostics.Stopwatch.StartNew();

        bool exists = EnginePipe.Exists("dms-freeze-test-" + Guid.NewGuid().ToString("N"));

        Assert.False(exists);
        Assert.True(clock.Elapsed < TimeSpan.FromSeconds(5), "the check must not wait for the pipe");
    }

    [Fact]
    public void AskingForTheRealEnginePipe_NeverThrows_WhateverThisMachineHas()
    {
        // A development workstation has no engine; a managed one does. Either way the answer is a plain yes or no, never an exception.
        Exception? error = Record.Exception(() => EnginePipe.Exists());

        Assert.Null(error);
    }
}
