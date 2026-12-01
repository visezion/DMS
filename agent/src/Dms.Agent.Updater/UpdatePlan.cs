using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Updater;

/// <summary>The hand-over file written by the agent (property names are the contract with <c>UpdatePlanFile</c> in Dms.Agent.Core).</summary>
public sealed class UpdatePlan
{
    [JsonPropertyName("pending_id")] public string PendingId { get; set; } = string.Empty;
    [JsonPropertyName("install_directory")] public string InstallDirectory { get; set; } = string.Empty;
    [JsonPropertyName("source_directory")] public string SourceDirectory { get; set; } = string.Empty;
    [JsonPropertyName("backup_directory")] public string BackupDirectory { get; set; } = string.Empty;
    [JsonPropertyName("health_path")] public string HealthPath { get; set; } = string.Empty;
    [JsonPropertyName("result_path")] public string ResultPath { get; set; } = string.Empty;
    [JsonPropertyName("rollback_window_minutes")] public int RollbackWindowMinutes { get; set; } = 10;
    [JsonPropertyName("service_names")] public List<string> ServiceNames { get; set; } = [];

    /// <summary>The verified SHA-256 of the package (goes into the update record). Empty for plans of older agents.</summary>
    [JsonPropertyName("target_sha256")] public string TargetSha256 { get; set; } = string.Empty;

    /// <summary>The SYSTEM-only <c>Security</c> folder that holds the integrity manifest, the backup and the update record. Empty: no baseline refresh (older agents).</summary>
    [JsonPropertyName("security_directory")] public string SecurityDirectory { get; set; } = string.Empty;

    public static UpdatePlan? Parse(string json)
    {
        try
        {
            UpdatePlan? plan = JsonSerializer.Deserialize<UpdatePlan>(json);
            if (plan is null || string.IsNullOrWhiteSpace(plan.PendingId) || string.IsNullOrWhiteSpace(plan.InstallDirectory)
                || string.IsNullOrWhiteSpace(plan.SourceDirectory) || string.IsNullOrWhiteSpace(plan.BackupDirectory)
                || string.IsNullOrWhiteSpace(plan.HealthPath) || string.IsNullOrWhiteSpace(plan.ResultPath))
            {
                return null;
            }

            return plan;
        }
        catch (JsonException)
        {
            return null;
        }
    }
}
