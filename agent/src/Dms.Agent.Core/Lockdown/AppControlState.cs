using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Lockdown;

/// <summary>What the agent remembers about its App Control deployment. Lives in the agent state folder, which survives a restart of a protected device.</summary>
public sealed class AppControlState
{
    [JsonPropertyName("policy_id")] public string? PolicyId { get; set; }
    [JsonPropertyName("supplemental_policy_id")] public string? SupplementalPolicyId { get; set; }
    [JsonPropertyName("mode")] public string Mode { get; set; } = "none";
    [JsonPropertyName("base_fingerprint")] public string? BaseFingerprint { get; set; }
    [JsonPropertyName("supplemental_fingerprint")] public string? SupplementalFingerprint { get; set; }
    [JsonPropertyName("revision")] public int Revision { get; set; }
    [JsonPropertyName("counter")] public int Counter { get; set; }
    [JsonPropertyName("deployed_at_utc")] public DateTimeOffset? DeployedAtUtc { get; set; }

    /// <summary>When the current base content first ran in audit mode on this device.</summary>
    [JsonPropertyName("audit_started_utc")] public DateTimeOffset? AuditStartedUtc { get; set; }

    /// <summary>Fingerprint of the base content that was audited (enforce is only allowed for exactly this content).</summary>
    [JsonPropertyName("audited_base_fingerprint")] public string? AuditedBaseFingerprint { get; set; }

    [JsonPropertyName("enforced_since_utc")] public DateTimeOffset? EnforcedSinceUtc { get; set; }
    [JsonPropertyName("approval_id")] public string? ApprovalId { get; set; }

    /// <summary>Set by the kill switch. An enforce request needs an approval that is newer than this.</summary>
    [JsonPropertyName("kill_switch_at_utc")] public DateTimeOffset? KillSwitchAtUtc { get; set; }

    [JsonPropertyName("cip_sha256")] public string? CipSha256 { get; set; }
    [JsonPropertyName("supplemental_cip_sha256")] public string? SupplementalCipSha256 { get; set; }
    [JsonPropertyName("method")] public string? Method { get; set; }
    [JsonPropertyName("reboot_required")] public bool RebootRequired { get; set; }
    [JsonPropertyName("last_config_json")] public string? LastConfigJson { get; set; }
    [JsonPropertyName("last_message")] public string? LastMessage { get; set; }

    public bool IsEnforcing => string.Equals(Mode, "enforce", StringComparison.OrdinalIgnoreCase);
    public bool IsAudit => string.Equals(Mode, "audit", StringComparison.OrdinalIgnoreCase);
}

public sealed class AppControlStateStore(string directory)
{
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };
    private string FilePath => Path.Combine(directory, "app-control-state.json");

    public AppControlState Load()
    {
        try
        {
            return File.Exists(FilePath) ? JsonSerializer.Deserialize<AppControlState>(File.ReadAllText(FilePath)) ?? new AppControlState() : new AppControlState();
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            // An unreadable state is treated as "never audited": enforce is then refused, never granted.
            return new AppControlState();
        }
    }

    public void Save(AppControlState state)
    {
        Directory.CreateDirectory(directory);
        string temp = FilePath + ".tmp";
        File.WriteAllText(temp, JsonSerializer.Serialize(state, Options));
        File.Move(temp, FilePath, overwrite: true);
    }

    public void Clear()
    {
        try
        {
            File.Delete(FilePath);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Nothing to clear.
        }
    }
}

public sealed record GateDecision(AppControlMode EffectiveMode, string? RefusalCode, string? Message)
{
    public bool Refused => RefusalCode is not null;
}

/// <summary>
/// The safety net around enforce mode. The server asks for a mode; the agent decides what is safe on this device:
/// every policy content is deployed in audit first; enforce needs a human approval, a long enough audit period of exactly this content on this device,
/// no would-block events for the DMS components, and a newer approval after a kill switch. A refusal never leaves the device unmanaged: it runs the audit version.
/// </summary>
public static class AppControlSafetyGate
{
    public static readonly TimeSpan ApprovalMaxAge = TimeSpan.FromDays(30);

    public static GateDecision Evaluate(AppControlConfig config, AppControlState state, CodeIntegritySummary? auditSummary, DateTimeOffset nowUtc)
    {
        if (config.Mode == AppControlMode.Audit)
        {
            return new GateDecision(AppControlMode.Audit, null, null);
        }

        string fingerprint = config.BaseFingerprint();

        // Already enforcing exactly this content: keep it (the approval was checked when it was switched on).
        if (state.IsEnforcing && state.BaseFingerprint == fingerprint && state.PolicyId is not null && Guid.TryParse(state.PolicyId, out var current) && current == config.PolicyId)
        {
            return new GateDecision(AppControlMode.Enforce, null, null);
        }

        AppControlApproval? approval = config.Approval;
        if (approval is null)
        {
            return Refuse("approval_missing", "enforce needs an approval (approval_id, approved_by, approver_type, approved_at_utc)");
        }

        if (approval.ApproverType != "human")
        {
            return Refuse("approval_not_human", "enforce can only be approved by a human operator");
        }

        if (approval.ApprovedAtUtc > nowUtc.AddMinutes(5))
        {
            return Refuse("approval_in_future", "the approval timestamp is in the future");
        }

        if (nowUtc - approval.ApprovedAtUtc > ApprovalMaxAge)
        {
            return Refuse("approval_stale", "the approval is older than 30 days");
        }

        if (state.KillSwitchAtUtc is { } killed && approval.ApprovedAtUtc <= killed)
        {
            return Refuse("kill_switch_active", "enforce was reverted by the kill switch; a newer approval is needed");
        }

        if (state.AuditedBaseFingerprint != fingerprint || state.AuditStartedUtc is null)
        {
            return Refuse("base_not_audited", "this policy content has not run in audit mode on this device");
        }

        TimeSpan audited = nowUtc - state.AuditStartedUtc.Value;
        if (audited < TimeSpan.FromHours(config.MinAuditHours))
        {
            return Refuse("audit_period_not_met", $"audit has run for {(int)audited.TotalHours} h, {config.MinAuditHours} h are required");
        }

        if (auditSummary is null)
        {
            return Refuse("audit_events_unavailable", "the Code Integrity log could not be read, so the audit result is unknown");
        }

        if (auditSummary.DmsComponentWouldBlock > 0)
        {
            return Refuse("dms_component_would_block", $"{auditSummary.DmsComponentWouldBlock} audit events show that a DMS component would be blocked");
        }

        return new GateDecision(AppControlMode.Enforce, null, null);
    }

    private static GateDecision Refuse(string code, string message) => new(AppControlMode.Audit, code, message);
}
