using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Persistence;

/// <summary>
/// Directory layout of the engine's data. Production root is <c>C:\ProgramData\DMS\Freeze</c> with
/// <c>state</c>, <c>events</c>, <c>logs</c> and <c>secrets</c> below it; tests use a temp directory.
/// The service excludes all four directories from the write filter before it enables protection.
/// </summary>
public sealed class EngineLayout
{
    public EngineLayout(string root)
    {
        Root = Path.GetFullPath(root);
    }

    public string Root { get; }

    /// <summary>Engine state (A/B slot files).</summary>
    public string StateDirectory => Path.Combine(Root, "state");

    /// <summary>Append-only event store.</summary>
    public string EventsDirectory => Path.Combine(Root, "events");

    /// <summary>Rolling log files.</summary>
    public string LogsDirectory => Path.Combine(Root, "logs");

    /// <summary>Recovery secret (DPAPI), local password hash, recovery challenge state.</summary>
    public string SecretsDirectory => Path.Combine(Root, "secrets");

    /// <summary>The directories that must survive a restore.</summary>
    public IReadOnlyList<string> PersistentDirectories => [StateDirectory, EventsDirectory, LogsDirectory, SecretsDirectory];

    public static EngineLayout Production(IPlatform platform) =>
        new(Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze"));

    /// <summary>Creates the directories and restricts the root and the secrets directory to SYSTEM and Administrators.</summary>
    public void EnsureCreated(IFileSecurity security)
    {
        Directory.CreateDirectory(Root);
        foreach (string directory in PersistentDirectories)
        {
            Directory.CreateDirectory(directory);
        }

        security.RestrictToSystemAndAdministrators(Root, isDirectory: true);
        security.RestrictToSystemAndAdministrators(SecretsDirectory, isDirectory: true);
    }
}
