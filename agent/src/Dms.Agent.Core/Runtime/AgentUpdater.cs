using System.Diagnostics;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Security;

namespace Dms.Agent.Core.Runtime;

/// <summary>The canonical Windows service name of the agent and the name older installations may still use.</summary>
public static class AgentServiceNames
{
    public const string Canonical = "DMSAgent";

    /// <summary>The name <c>Program.cs</c> used to register (with a space). Installations created by the installer script use <see cref="Canonical"/>.</summary>
    public const string Legacy = "DMS Agent";

    /// <summary>Both names, canonical first (the watchdog and the updater act on whichever exists).</summary>
    public static readonly string[] All = [Canonical, Legacy];

    /// <summary>The configured name (<c>DMS_SERVICE_NAME</c>), else the canonical one.</summary>
    public static string Configured(Func<string, string?>? environment = null)
    {
        string? value = (environment ?? Environment.GetEnvironmentVariable).Invoke("DMS_SERVICE_NAME");
        return string.IsNullOrWhiteSpace(value) ? Canonical : value.Trim();
    }

    /// <summary>The installed name: the canonical one if it exists, else the legacy one, else the canonical one.</summary>
    public static string ResolveInstalled(Func<string, bool> exists) =>
        exists(Canonical) ? Canonical : exists(Legacy) ? Legacy : Canonical;
}

/// <summary>Everything the detached updater needs; written into the plan file and into <c>pending-update.json</c>.</summary>
public sealed class AgentUpdatePlan
{
    public required string PendingId { get; init; }

    public required string InstallDirectory { get; init; }

    /// <summary>The verified, extracted new files (the folder that holds <c>Dms.Agent.Service.exe</c>).</summary>
    public required string SourceDirectory { get; init; }

    /// <summary>A copy of the running version, kept so that the update can be undone.</summary>
    public required string BackupDirectory { get; init; }

    public required string HealthPath { get; init; }

    public required string ResultPath { get; init; }

    public int RollbackWindowMinutes { get; init; } = 10;

    public string TargetSha256 { get; init; } = string.Empty;

    /// <summary>Where the integrity manifest, backup and update record live; the updater refreshes them after the swap. Empty: no refresh.</summary>
    public string SecurityDirectory { get; init; } = string.Empty;
}

public interface IUpdateLauncher
{
    /// <summary>Starts the detached updater (<c>Dms.Agent.Updater.exe</c>) for <paramref name="plan"/>.</summary>
    void Launch(AgentUpdatePlan plan);
}

/// <summary>The hand-over file for <c>Dms.Agent.Updater.exe</c> (property names are the contract with <c>UpdatePlan</c> in Dms.Agent.Updater).</summary>
public sealed class UpdatePlanFile
{
    [JsonPropertyName("pending_id")] public string PendingId { get; set; } = string.Empty;
    [JsonPropertyName("install_directory")] public string InstallDirectory { get; set; } = string.Empty;
    [JsonPropertyName("source_directory")] public string SourceDirectory { get; set; } = string.Empty;
    [JsonPropertyName("backup_directory")] public string BackupDirectory { get; set; } = string.Empty;
    [JsonPropertyName("health_path")] public string HealthPath { get; set; } = string.Empty;
    [JsonPropertyName("result_path")] public string ResultPath { get; set; } = string.Empty;
    [JsonPropertyName("rollback_window_minutes")] public int RollbackWindowMinutes { get; set; }
    [JsonPropertyName("service_names")] public List<string> ServiceNames { get; set; } = [];
    [JsonPropertyName("target_sha256")] public string TargetSha256 { get; set; } = string.Empty;
    [JsonPropertyName("security_directory")] public string SecurityDirectory { get; set; } = string.Empty;

    public static UpdatePlanFile From(AgentUpdatePlan plan) => new()
    {
        PendingId = plan.PendingId,
        InstallDirectory = plan.InstallDirectory,
        SourceDirectory = plan.SourceDirectory,
        BackupDirectory = plan.BackupDirectory,
        HealthPath = plan.HealthPath,
        ResultPath = plan.ResultPath,
        RollbackWindowMinutes = Math.Clamp(plan.RollbackWindowMinutes, 3, 60),
        ServiceNames = [.. AgentServiceNames.All],
        TargetSha256 = plan.TargetSha256,
        SecurityDirectory = plan.SecurityDirectory,
    };

    public string ToJson() => JsonSerializer.Serialize(this);
}

/// <summary>
/// Starts <c>Dms.Agent.Updater.exe</c> (plain C#, shipped in the agent folder, which the DMS base policy allows by path rule): no PowerShell,
/// so the update works under an enforced App Control policy. The plan goes into the SYSTEM-only update folder; its SHA-256 is passed on the
/// command line so that the updater refuses a plan that changed in between.
/// </summary>
public sealed class ExeUpdateLauncher : IUpdateLauncher
{
    public const string UpdaterExeName = "Dms.Agent.Updater.exe";

    public void Launch(AgentUpdatePlan plan)
    {
        // The installed updater first (path-allowed). An agent that predates the updater has none: use the one of the verified new package.
        string exe = Path.Combine(plan.InstallDirectory, UpdaterExeName);
        if (!File.Exists(exe))
        {
            exe = Path.Combine(plan.SourceDirectory, UpdaterExeName);
        }

        if (!File.Exists(exe))
        {
            throw new FileNotFoundException("the update package does not contain " + UpdaterExeName, exe);
        }

        string planPath = Path.Combine(Path.GetDirectoryName(plan.ResultPath)!, "update-plan.json");
        byte[] bytes = Encoding.UTF8.GetBytes(UpdatePlanFile.From(plan).ToJson());
        File.WriteAllBytes(planPath, bytes);
        Process.Start(new ProcessStartInfo
        {
            FileName = exe,
            ArgumentList = { "--plan", planPath, "--plan-sha256", Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(bytes)) },
            UseShellExecute = false,
            CreateNoWindow = true,
            WindowStyle = ProcessWindowStyle.Hidden,
        });
    }
}

public static class AgentPackageLayout
{
    internal static readonly string[] RequiredFiles =
    [
        "Dms.Agent.Service.exe",
        "Dms.Agent.Service.dll",
        "Dms.Agent.Core.dll",
        "Dms.Freeze.Client.dll",
        "Dms.Freeze.Core.dll",
        "Dms.Agent.Service.deps.json",
        "Dms.Agent.Service.runtimeconfig.json",
        "Dms.Agent.Updater.exe",
        "Dms.Agent.Updater.dll",
    ];

    /// <summary>The folder inside the extracted package that holds the agent: <c>agent\</c> (the layout of the release zip) or the root itself.</summary>
    public static string? FindAgentRoot(string extractedDirectory)
    {
        foreach (string candidate in new[] { Path.Combine(extractedDirectory, "agent"), extractedDirectory })
        {
            if (File.Exists(Path.Combine(candidate, "Dms.Agent.Service.exe")))
            {
                return candidate;
            }
        }

        return null;
    }

    public static IReadOnlyList<string> Missing(string agentRoot) =>
        RequiredFiles.Where(file => !File.Exists(Path.Combine(agentRoot, file))).ToList();
}

/// <summary>The hand-over between the old and the new version during an update (all files in the SYSTEM-only update folder).</summary>
public sealed class AgentUpdateState
{
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };
    private readonly string _directory;

    public AgentUpdateState(string updatesDirectory)
    {
        _directory = updatesDirectory;
    }

    public string PendingPath => Path.Combine(_directory, "pending-update.json");

    public string HealthPath => Path.Combine(_directory, "update-health.json");

    public string ResultPath => Path.Combine(_directory, "update-result.json");

    public void WritePending(AgentUpdatePlan plan)
    {
        Directory.CreateDirectory(_directory);
        foreach (string stale in new[] { HealthPath, ResultPath })
        {
            if (File.Exists(stale))
            {
                File.Delete(stale);
            }
        }

        File.WriteAllText(PendingPath, JsonSerializer.Serialize(new PendingUpdate
        {
            PendingId = plan.PendingId,
            StartedAt = DateTimeOffset.UtcNow,
            DeadlineAt = DateTimeOffset.UtcNow.AddMinutes(plan.RollbackWindowMinutes),
            BackupDirectory = plan.BackupDirectory,
            TargetSha256 = plan.TargetSha256,
        }, Options));
    }

    /// <summary>
    /// Called by the running agent after a successful check-in: when an update is pending, the new version tells the updater that it is
    /// alive and in contact with the server (the updater then commits instead of rolling back).
    /// </summary>
    public bool MarkHealthyIfPending(string agentVersion)
    {
        PendingUpdate? pending = ReadPending();
        if (pending is null || File.Exists(HealthPath))
        {
            return false;
        }

        File.WriteAllText(HealthPath, JsonSerializer.Serialize(new { pending_id = pending.PendingId, version = agentVersion, at = DateTimeOffset.UtcNow.ToString("O") }));
        return true;
    }

    /// <summary>The outcome that the updater wrote (<c>committed</c>, <c>rolled_back</c>, <c>rollback_failed</c>); the state files are removed afterwards. <c>null</c> while nothing finished.</summary>
    public UpdateOutcome? CollectOutcome()
    {
        if (!File.Exists(ResultPath))
        {
            return null;
        }

        try
        {
            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(ResultPath));
            JsonElement root = document.RootElement;
            var outcome = new UpdateOutcome(
                root.TryGetProperty("pending_id", out JsonElement id) ? id.GetString() ?? string.Empty : string.Empty,
                root.TryGetProperty("status", out JsonElement status) ? status.GetString() ?? string.Empty : string.Empty,
                root.TryGetProperty("detail", out JsonElement detail) ? detail.GetString() ?? string.Empty : string.Empty);
            foreach (string path in new[] { PendingPath, HealthPath, ResultPath })
            {
                if (File.Exists(path))
                {
                    File.Delete(path);
                }
            }

            return outcome;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public PendingUpdate? ReadPending()
    {
        try
        {
            return File.Exists(PendingPath) ? JsonSerializer.Deserialize<PendingUpdate>(File.ReadAllText(PendingPath)) : null;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public sealed record UpdateOutcome(string PendingId, string Status, string Detail);

    public sealed class PendingUpdate
    {
        [JsonPropertyName("pending_id")]
        public string PendingId { get; set; } = string.Empty;

        [JsonPropertyName("started_at")]
        public DateTimeOffset StartedAt { get; set; }

        [JsonPropertyName("deadline_at")]
        public DateTimeOffset DeadlineAt { get; set; }

        [JsonPropertyName("backup_directory")]
        public string BackupDirectory { get; set; } = string.Empty;

        [JsonPropertyName("target_sha256")]
        public string TargetSha256 { get; set; } = string.Empty;
    }
}
