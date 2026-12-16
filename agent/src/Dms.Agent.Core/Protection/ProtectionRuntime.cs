using System.Security.AccessControl;
using System.Security.Principal;
using Dms.Agent.Core.Protection.Platform;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Reporting;

namespace Dms.Agent.Core.Protection;

/// <summary>Restricts a directory to SYSTEM and Administrators (no inheritance), as required for everything the agent excludes from the write filter.</summary>
public static class DirectoryAcl
{
    public static void RestrictToSystemAndAdministrators(string path)
    {
        var directory = new DirectoryInfo(path);
        var security = new DirectorySecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        const InheritanceFlags inherit = InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit;
        foreach (WellKnownSidType sid in new[] { WellKnownSidType.LocalSystemSid, WellKnownSidType.BuiltinAdministratorsSid })
        {
            security.AddAccessRule(new FileSystemAccessRule(
                new SecurityIdentifier(sid, null), FileSystemRights.FullControl, inherit, PropagationFlags.None, AccessControlType.Allow));
        }

        directory.SetAccessControl(security);
    }
}

/// <summary>
/// Everything the protection integration needs from the outside world, in one place: the engine client, the report service, the
/// process runner, the Windows session API, the UDP sender, the artifact downloader, the well-known paths, the clock and the delay.
/// Production uses <see cref="CreateDefault"/>; tests construct their own with fakes.
/// </summary>
public sealed class ProtectionRuntime
{
    private static readonly Lazy<ProtectionRuntime> DefaultInstance = new(() => CreateDefault());

    public required IFreezeEngineClient Engine { get; init; }

    public required ProtectionReportService Reports { get; init; }

    public IProtectionLogger Log { get; init; } = NullProtectionLogger.Instance;

    public IProcessRunner Processes { get; init; } = new SystemProcessRunner();

    public IWtsApi Wts { get; init; } = new WtsApi();

    public IUdpSender Udp { get; init; } = new UdpSender();

    public IArtifactDownloader Downloader { get; init; } = new ArtifactDownloader();

    public ProtectionPaths Paths { get; init; } = ProtectionPaths.FromEnvironment();

    public Func<DateTimeOffset> Clock { get; init; } = () => DateTimeOffset.UtcNow;

    public Func<TimeSpan, CancellationToken, Task> Delay { get; init; } = (time, token) => Task.Delay(time, token);

    /// <summary>Applied to the directory that holds the maintenance state (owner-only ACL). Tests pass <c>null</c>.</summary>
    public Action<string>? HardenDirectory { get; init; } = DirectoryAcl.RestrictToSystemAndAdministrators;

    /// <summary>
    /// The version of the installed engine read from its program file, for when the engine does not answer (a stopped service must not make
    /// a downgrade invisible). <c>null</c> when it cannot be read.
    /// </summary>
    public Func<ProtectionPaths, string?> ReadInstalledEngineVersion { get; init; } = ReadEngineFileVersion;

    private static string? ReadEngineFileVersion(ProtectionPaths paths)
    {
        try
        {
            string file = Path.Combine(paths.EngineInstallDirectory, "Dms.Freeze.Service.exe");
            return File.Exists(file) ? System.Diagnostics.FileVersionInfo.GetVersionInfo(file).ProductVersion : null;
        }
        catch (Exception)
        {
            return null;
        }
    }

    private ProtectionCommandJournal? _journal;
    private TrustedStateLink? _stateLink;

    /// <summary>
    /// Decides whether the agent state directory may be a junction (the vhdx and native providers make it one so that it survives the frozen
    /// restarts): only when the latest protection report lists it as durable and the junction and its target are admin-only local folders.
    /// </summary>
    public TrustedStateLink StateLink
    {
        get => _stateLink ??= new TrustedStateLink(Paths.AgentStateDirectory, () => Reports.DurablePathsCurrent);
        init => _stateLink = value;
    }

    /// <summary>The durable <c>command_id</c> journal of the agent-side protection jobs (idempotency across restarts, contract section 4).</summary>
    public ProtectionCommandJournal Journal
    {
        get => _journal ??= new ProtectionCommandJournal(Path.Combine(Paths.AgentStateDirectory, "commands"), Clock, HardenDirectory, StateLink.Allows);
        init => _journal = value;
    }

    /// <summary>The runtime used when nothing else is wired in (the parameterless <c>ApiClient</c> / <c>PolicyApplyHandler</c> constructors).</summary>
    public static ProtectionRuntime Default => DefaultInstance.Value;

    /// <summary>The production wiring: the engine over its named pipe (the agent runs as SYSTEM and needs no credentials) and the real read-only probe.</summary>
    public static ProtectionRuntime CreateDefault(IProtectionLogger? logger = null, ProtectionPaths? paths = null)
    {
        IProtectionLogger log = new RedactingProtectionLogger(logger ?? NullProtectionLogger.Instance);

        // A missing pipe makes the client wait for its connect timeout on every call; keep it short.
        var client = new FreezeEngineClient(new FreezeClientOptions { ConnectTimeout = TimeSpan.FromSeconds(2) });
        var collector = new ProtectionReportCollector(client, ProtectionProbe.CreateDefault());
        var reports = new ProtectionReportService(client, new FreezeProtectionReportSource(collector), log);
        reports.EngineStarter = new EngineServiceStarter(
            new WindowsEngineServiceControl(), log, securityEvent: (kind, detail) => Dms.Agent.Core.Security.AgentSecurityContext.Current.Events.Record(kind, detail));

        return new ProtectionRuntime
        {
            Engine = client,
            Reports = reports,
            Log = log,
            Paths = paths ?? ProtectionPaths.FromEnvironment(),
        };
    }
}
