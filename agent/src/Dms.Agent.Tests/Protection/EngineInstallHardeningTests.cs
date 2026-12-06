using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

public class EngineVersionTests
{
    [Theory]
    [InlineData("0.1.0", true)]
    [InlineData("1.2.3", true)]
    [InlineData("v1.2.3", true)]
    [InlineData("1.2.3-rc.1", true)]
    [InlineData("1.2.3-rc.1+abc123", true)]
    [InlineData("0.1.0+8d2a571e", true)]
    [InlineData("10.20.30", true)]
    [InlineData("1.2", false)]
    [InlineData("1", false)]
    [InlineData("1.2.3.4", false)]
    [InlineData("1.2.x", false)]
    [InlineData("1.2.3-", false)]
    [InlineData("1.2.3-a..b", false)]
    [InlineData("latest", false)]
    [InlineData("", false)]
    [InlineData(null, false)]
    [InlineData("99999999999999999999.0.0", false)]
    public void ParsingFollowsTheShapeTheServerOffers(string? text, bool wellFormed)
    {
        Assert.Equal(wellFormed, EngineVersion.IsWellFormed(text));
    }

    [Theory]
    [InlineData("0.1.0", "0.1.0", 0)]
    [InlineData("0.2.0", "0.1.0", 1)]
    [InlineData("0.1.0", "0.2.0", -1)]
    [InlineData("1.0.0", "0.9.9", 1)]
    [InlineData("0.10.0", "0.9.0", 1)] // numbers, not text
    [InlineData("1.2.3", "1.2.4", -1)]
    [InlineData("1.0.0", "1.0.0-rc.1", 1)] // a pre-release sorts before its release
    [InlineData("1.0.0-rc.1", "1.0.0", -1)]
    [InlineData("1.0.0-alpha", "1.0.0-beta", -1)]
    [InlineData("1.0.0-rc.2", "1.0.0-rc.11", -1)] // numeric identifiers compare as numbers
    [InlineData("1.0.0-rc.1", "1.0.0-rc", 1)] // more identifiers win when the prefix is equal
    [InlineData("1.0.0-1", "1.0.0-a", -1)] // numeric identifiers sort before alphanumeric ones
    [InlineData("0.1.0+aaa", "0.1.0+zzz", 0)] // build metadata is ignored
    [InlineData("0.1.0+aaa", "0.1.0", 0)]
    public void OrderingIsSemanticVersioning(string left, string right, int expectedSign)
    {
        Assert.True(EngineVersion.TryParse(left, out ParsedEngineVersion l));
        Assert.True(EngineVersion.TryParse(right, out ParsedEngineVersion r));

        Assert.Equal(expectedSign, Math.Sign(EngineVersion.Compare(l, r)));
        Assert.Equal(-expectedSign, Math.Sign(EngineVersion.Compare(r, l)));
    }
}

public class EngineInstallHardeningTests
{
    private const string Url = "https://dms.example/api/v1/protection/engine-releases/abc/download?expires=1&signature=zz";

    private static Dictionary<string, object?> Payload(byte[] package, string version = "0.2.0")
    {
        return new Dictionary<string, object?>
        {
            ["version"] = version,
            ["artifact_url"] = Url,
            ["sha256"] = EngineRelease.Sha256(package),
            ["size_bytes"] = package.Length,
            ["command_id"] = Envelopes.NewId(),
        };
    }

    private static void InstallerBringsEngineUp(TestEnv env, string version, int exitCode = 0) =>
        env.Processes.Handler = request =>
        {
            if (request.Arguments.Any(a => a.EndsWith("install-engine.ps1", StringComparison.OrdinalIgnoreCase)) && exitCode == 0)
            {
                env.Engine.Installed = true;
                env.Engine.Version = version;
            }

            return new ProcessResult(exitCode, "[install] Done.", exitCode == 0 ? string.Empty : "installer failed");
        };

    private static TestEnv ThawedEnvWithEngine(string installedVersion) => new(e =>
    {
        e.Engine.SessionThawed = true;
        e.Engine.RequestedMode = RequestedMode.Thawed;
        e.Engine.Version = installedVersion;
    });

    // ----- SR-05: sha256 and size_bytes are mandatory -----

    [Theory]
    [InlineData("sha256")]
    [InlineData("size_bytes")]
    [InlineData("artifact_url")]
    [InlineData("version")]
    public async Task EveryFieldOfThePackageIsMandatory_AndNothingIsDownloadedWithoutThem(string missing)
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        Dictionary<string, object?> payload = Payload(package);
        payload.Remove(missing);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), payload);

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Contains(missing, run.Result.Str("message"));
        Assert.Empty(env.Downloader.Requests);
        Assert.Empty(env.Processes.Requests);
    }

    [Theory]
    [InlineData(0)]
    [InlineData(-5)]
    public async Task ASizeThatIsNotPositive_IsRejected(long size)
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        Dictionary<string, object?> payload = Payload(package);
        payload["size_bytes"] = size;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), payload);

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Empty(env.Downloader.Requests);
    }

    [Theory]
    [InlineData("0.2")]
    [InlineData("latest")]
    [InlineData("0.2.0.1")]
    [InlineData("0.2.0; calc")]
    public async Task AVersionThatIsNotOfTheServersShape_IsRejected(string version)
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, version));

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Empty(env.Downloader.Requests);
    }

    // ----- downgrades -----

    [Fact]
    public async Task ALowerVersion_IsRefusedBeforeAnythingIsDownloaded()
    {
        using TestEnv env = ThawedEnvWithEngine("0.3.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, "0.2.0"));

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Contains("0.3.0", run.Result.Str("message"));
        Assert.Contains("allow_downgrade", run.Result.Str("message"));
        Assert.Empty(env.Downloader.Requests);
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task ADowngrade_NeedsTheExplicitFlag_AndThenSaysSo()
    {
        using TestEnv env = ThawedEnvWithEngine("0.3.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0");
        Dictionary<string, object?> payload = Payload(package, "0.2.0");
        payload["allow_downgrade"] = true;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), payload);

        Assert.Equal("success", run.Status);
        Assert.Equal("0.2.0", run.Result.Str("engine_version"));
        Assert.Contains("downgrade", run.Result.GetProperty("warnings")[0].GetString(), StringComparison.OrdinalIgnoreCase);
        Assert.Contains("-Upgrade", Assert.Single(env.Processes.Requests).Arguments); // the installer replaces the program files, keeping the data
    }

    [Fact]
    public async Task AFalseFlag_DoesNotAllowADowngrade()
    {
        using TestEnv env = ThawedEnvWithEngine("0.3.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        Dictionary<string, object?> payload = Payload(package, "0.2.0");
        payload["allow_downgrade"] = false;

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), payload);

        Assert.Equal("state_conflict", run.Result.Str("error_code"));
    }

    [Theory]
    [InlineData("0.2.0", "0.2.0")] // the same version: a repair
    [InlineData("0.1.0", "0.2.0")] // an upgrade
    [InlineData("0.2.0+abc123", "0.2.0")] // build metadata is not a version difference
    [InlineData("0.2.0-rc.1", "0.2.0")] // a release replaces its pre-release
    public async Task SameOrNewerVersions_AreInstalledWithoutAFlag(string installed, string requested)
    {
        using TestEnv env = ThawedEnvWithEngine(installed);
        byte[] package = EngineRelease.CreatePackage(requested);
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, requested);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, requested));

        Assert.Equal("success", run.Status);
        Assert.False(run.Result.Has("warnings"));
    }

    [Fact]
    public async Task APreReleaseOfTheInstalledVersion_IsALowerVersion()
    {
        using TestEnv env = ThawedEnvWithEngine("0.2.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0-rc.1");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, "0.2.0-rc.1"));

        Assert.Equal("state_conflict", run.Result.Str("error_code"));
    }

    [Fact]
    public async Task WhenTheInstalledVersionIsNotKnown_TheInstallGoesAheadWithAWarning()
    {
        using TestEnv env = new(e =>
        {
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: true) }; // installed, but silent
            e.Engine.SessionThawed = true;
        });
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.Contains("version is not known", run.Result.GetProperty("warnings")[0].GetString());
        Assert.True(run.Result.GetProperty("upgrade").GetBoolean());
    }

    [Fact]
    public async Task AFreshInstall_HasNothingToCompareWith()
    {
        using TestEnv env = new(e =>
        {
            e.Engine.Installed = false;
            e.Engine.SessionThawed = true;
            e.ReportSource = new ScriptedReportSource { Handler = _ => EngineRelease.ProbeReport(installed: false) };
        });
        byte[] package = EngineRelease.CreatePackage("0.0.1");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.0.1");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package, "0.0.1"));

        Assert.Equal("success", run.Status);
        Assert.False(run.Result.GetProperty("upgrade").GetBoolean());
        Assert.False(run.Result.Has("warnings"));
    }

    // ----- interrupted installs -----

    [Fact]
    public async Task AFailedInstaller_LeavesNoStagingFolderAndNoDownload()
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0", exitCode: 1);

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("install_failed", run.Result.Str("error_code"));
        Assert.False(Directory.Exists(env.Paths.EngineStagingRoot) && Directory.EnumerateFileSystemEntries(env.Paths.EngineStagingRoot).Any());
        string downloads = Path.Combine(env.Root, "downloads");
        Assert.False(Directory.Exists(downloads) && Directory.EnumerateFileSystemEntries(downloads).Any());
    }

    [Fact]
    public async Task WhenTheServiceStopsInTheMiddleOfTheInstall_TheCancellationPropagates_AndTheStagingIsCleaned()
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        using var stopping = new CancellationTokenSource();
        env.Processes.Handler = _ =>
        {
            stopping.Cancel(); // the service is stopped while the installer runs
            throw new OperationCanceledException(stopping.Token);
        };
        var handler = new ProtectionEngineInstallHandler(env.Runtime);

        await Assert.ThrowsAnyAsync<OperationCanceledException>(
            () => handler.ExecuteAsync(Envelopes.Make(handler.JobType, Payload(package)), stopping.Token));

        Assert.False(Directory.Exists(env.Paths.EngineStagingRoot) && Directory.EnumerateFileSystemEntries(env.Paths.EngineStagingRoot).Any());
    }

    [Fact]
    public async Task StagingFoldersOfAnEarlierInterruptedInstall_AreRemovedByTheNextOne_ButARecentOneIsLeftAlone()
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        string stale = Path.Combine(env.Paths.EngineStagingRoot, Guid.NewGuid().ToString("N")); // the agent names its folders like this
        string recent = Path.Combine(env.Paths.EngineStagingRoot, Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(stale);
        File.WriteAllText(Path.Combine(stale, "package.zip"), "left behind");
        Directory.CreateDirectory(recent);
        Directory.SetLastWriteTimeUtc(stale, DateTime.UtcNow.AddHours(-5));
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0");

        var run = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), Payload(package));

        Assert.Equal("success", run.Status);
        Assert.False(Directory.Exists(stale));
        Assert.True(Directory.Exists(recent));
    }

    [Fact]
    public async Task ARepeatedCommand_AfterASuccessfulInstall_DoesNotDownloadOrInstallAgain()
    {
        using TestEnv env = ThawedEnvWithEngine("0.1.0");
        byte[] package = EngineRelease.CreatePackage("0.2.0");
        env.Downloader.Content = package;
        InstallerBringsEngineUp(env, "0.2.0");
        Dictionary<string, object?> payload = Payload(package);

        var first = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.Runtime), payload);
        var again = await HandlerRun.RunAsync(new ProtectionEngineInstallHandler(env.CreateRuntime()), payload); // a new agent process

        Assert.Equal("success", first.Status);
        Assert.Equal("success", again.Status);
        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.Equal("0.2.0", again.Result.Str("engine_version")); // the original result
        Assert.Single(env.Downloader.Requests);
        Assert.Single(env.Processes.Requests);
    }
}
