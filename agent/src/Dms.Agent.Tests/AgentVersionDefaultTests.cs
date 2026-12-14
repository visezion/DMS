using System.Text.RegularExpressions;
using Xunit;

namespace Dms.Agent.Tests;

/// <summary>
/// A build without -p:Version reports the version in agent/Directory.Build.props. It must equal the backend's
/// AgentVersionGuard::SOURCE_FEATURE_LEVEL, so a PC running an unversioned build is not treated as an old agent. The build scripts pass -p:Version
/// themselves (checked here too), which wins over the default.
/// </summary>
public sealed class AgentVersionDefaultTests
{
    private static string RepoRoot()
    {
        string? dir = AppContext.BaseDirectory;
        while (dir is not null)
        {
            if (File.Exists(Path.Combine(dir, "backend", "app", "Services", "Agent", "AgentVersionGuard.php")))
            {
                return dir;
            }

            dir = Path.GetDirectoryName(dir);
        }

        throw new InvalidOperationException("The repository root was not found above " + AppContext.BaseDirectory);
    }

    private static string GuardLevel()
    {
        string php = File.ReadAllText(Path.Combine(RepoRoot(), "backend", "app", "Services", "Agent", "AgentVersionGuard.php"));
        Match match = Regex.Match(php, @"const\s+SOURCE_FEATURE_LEVEL\s*=\s*'([0-9]+\.[0-9]+\.[0-9]+)'");
        Assert.True(match.Success, "SOURCE_FEATURE_LEVEL was not found in AgentVersionGuard.php");
        return match.Groups[1].Value;
    }

    private static string PropsDefault()
    {
        string props = File.ReadAllText(Path.Combine(RepoRoot(), "agent", "Directory.Build.props"));
        Match match = Regex.Match(props, @"<Version\s+Condition=""'\$\(Version\)'\s*==\s*''"">([0-9]+\.[0-9]+\.[0-9]+)</Version>");
        Assert.True(match.Success, "The default <Version> was not found in agent/Directory.Build.props");
        return match.Groups[1].Value;
    }

    [Fact]
    public void The_default_agent_version_equals_the_backend_source_feature_level()
    {
        Assert.Equal(GuardLevel(), PropsDefault());
    }

    [Fact]
    public void An_unversioned_build_of_the_agent_assembly_carries_the_default()
    {
        // The test project is built without -p:Version, so the assembly it references shows the default.
        string? informational = typeof(Dms.Agent.Core.Diagnostics.DiagnosticsRedactor).Assembly
            .GetCustomAttributes(typeof(System.Reflection.AssemblyInformationalVersionAttribute), false)
            .Cast<System.Reflection.AssemblyInformationalVersionAttribute>().FirstOrDefault()?.InformationalVersion;
        Assert.NotNull(informational);
        Assert.StartsWith(PropsDefault(), informational);
    }

    [Fact]
    public void The_build_scripts_still_pass_their_own_version()
    {
        string scripts = Path.Combine(RepoRoot(), "backend", "scripts");
        Assert.Contains("-p:Version=$safeVersion", File.ReadAllText(Path.Combine(scripts, "build-agent.ps1")));
        Assert.Contains("-p:Version=\"$safe_version\"", File.ReadAllText(Path.Combine(scripts, "build-agent.sh")));
    }
}
