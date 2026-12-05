using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Models;

/// <summary>
/// The persisted engine state. Everything that must survive a restart of the service or of the machine lives here
/// (the file is stored in an exclusion-protected directory so it also survives a restore).
/// </summary>
public sealed class EngineState
{
    public const int CurrentSchemaVersion = 1;

    [JsonPropertyName("schema_version")] public int SchemaVersion { get; set; } = CurrentSchemaVersion;

    [JsonPropertyName("install_id")] public string InstallId { get; set; } = Guid.NewGuid().ToString();

    /// <summary>Monotonic counter increased by every persisted mutation.</summary>
    [JsonPropertyName("state_revision")] public long StateRevision { get; set; }

    /// <summary><c>null</c> until a mode was requested for the first time.</summary>
    [JsonPropertyName("requested_mode")] public RequestedMode? RequestedMode { get; set; }

    [JsonPropertyName("configuration")] public ProtectionConfiguration? Configuration { get; set; }

    /// <summary>Remaining thawed boots (contract 1.4). Only meaningful in <see cref="Models.RequestedMode.ThawedRestarts"/>.</summary>
    [JsonPropertyName("thaw_restarts_remaining")] public int? ThawRestartsRemaining { get; set; }

    [JsonPropertyName("maintenance")] public MaintenanceSession? Maintenance { get; set; }

    [JsonPropertyName("emergency_recovery")] public bool EmergencyRecovery { get; set; }

    [JsonPropertyName("last_boot")] public BootRecord? LastBoot { get; set; }

    [JsonPropertyName("recent_commands")] public List<CommandRecord> RecentCommands { get; set; } = new();

    [JsonPropertyName("restart_attempts")] public List<RestartAttempt> RestartAttempts { get; set; } = new();

    [JsonPropertyName("pending_restart")] public PendingRestartIntent? PendingRestart { get; set; }

    [JsonPropertyName("blocked_restart")] public BlockedRestartInfo? BlockedRestart { get; set; }

    /// <summary>File exclusions the engine itself added to the provider (only these are ever removed again).</summary>
    [JsonPropertyName("managed_file_exclusions")] public List<string> ManagedFileExclusions { get; set; } = new();

    [JsonPropertyName("managed_registry_exclusions")] public List<string> ManagedRegistryExclusions { get; set; } = new();

    /// <summary>Last overlay status an event was emitted for (de-duplicates threshold events).</summary>
    [JsonPropertyName("last_overlay_status")] public OverlayStatus LastOverlayStatus { get; set; } = OverlayStatus.Normal;

    /// <summary>Settings the thawed_locked restriction changed and must restore.</summary>
    [JsonPropertyName("session_restriction")] public SessionRestrictionState? SessionRestriction { get; set; }

    /// <summary><c>managed</c> once a server issued command (one carrying a command id) has been accepted, else <c>standalone</c>.</summary>
    [JsonPropertyName("operating_mode")] public string OperatingMode { get; set; } = "standalone";

    [JsonPropertyName("created_at")] public DateTimeOffset CreatedAt { get; set; }

    [JsonPropertyName("updated_at")] public DateTimeOffset UpdatedAt { get; set; }

    public EngineState Clone() => FreezeJson.Deserialize<EngineState>(FreezeJson.Serialize(this))!;
}

/// <summary>The engine-tracked maintenance session (contract 4.1).</summary>
public sealed class MaintenanceSession
{
    [JsonPropertyName("id")] public string Id { get; set; } = Guid.NewGuid().ToString();

    [JsonPropertyName("phase")] public MaintenancePhase Phase { get; set; } = MaintenancePhase.ThawRequested;

    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }

    [JsonPropertyName("deadline_at")] public DateTimeOffset DeadlineAt { get; set; }

    [JsonPropertyName("tasks_total")] public int TasksTotal { get; set; }

    [JsonPropertyName("tasks_completed")] public int TasksCompleted { get; set; }

    [JsonPropertyName("last_error")] public string? LastError { get; set; }

    /// <summary>The mode to re-request at the end (or at the deadline).</summary>
    [JsonPropertyName("prior_mode")] public RequestedMode PriorMode { get; set; }

    [JsonPropertyName("prior_thaw_restarts_remaining")] public int? PriorThawRestartsRemaining { get; set; }

    [JsonPropertyName("lock_users")] public bool LockUsers { get; set; }

    /// <summary>True when the current session was already thawed when the session began (no restarts needed).</summary>
    [JsonPropertyName("already_thawed_at_start")] public bool AlreadyThawedAtStart { get; set; }

    /// <summary>What to do about restarting when the deadline passes.</summary>
    [JsonPropertyName("on_deadline")] public RestartRequest OnDeadline { get; set; } = new() { When = RestartWhen.IfNoUsers, DelaySeconds = 120 };
}

/// <summary>Boot identity recorded by the engine to detect new boots.</summary>
public sealed class BootRecord
{
    [JsonPropertyName("boot_time")] public DateTimeOffset BootTime { get; set; }

    [JsonPropertyName("uptime_seconds")] public double UptimeSeconds { get; set; }

    [JsonPropertyName("seen_at")] public DateTimeOffset SeenAt { get; set; }

    /// <summary>Number of distinct boots the engine has observed (diagnostic).</summary>
    [JsonPropertyName("boot_count")] public long BootCount { get; set; }
}

/// <summary>Remembered outcome of an idempotent command (successful commands only).</summary>
public sealed class CommandRecord
{
    [JsonPropertyName("command_id")] public string CommandId { get; set; } = string.Empty;

    [JsonPropertyName("op")] public string Op { get; set; } = string.Empty;

    [JsonPropertyName("at")] public DateTimeOffset At { get; set; }

    /// <summary>Compact JSON of the original result object.</summary>
    [JsonPropertyName("result_json")] public string ResultJson { get; set; } = "{}";
}

/// <summary>One restart the engine requested; feeds the reboot-loop guard.</summary>
public sealed class RestartAttempt
{
    [JsonPropertyName("at")] public DateTimeOffset At { get; set; }

    [JsonPropertyName("source")] public string Source { get; set; } = string.Empty;

    [JsonPropertyName("reason")] public string Reason { get; set; } = string.Empty;
}

/// <summary>A restart waiting for the machine to have no signed-in users (<c>if_no_users</c>).</summary>
public sealed class PendingRestartIntent
{
    [JsonPropertyName("requested_at")] public DateTimeOffset RequestedAt { get; set; }

    [JsonPropertyName("delay_seconds")] public int DelaySeconds { get; set; }

    [JsonPropertyName("message")] public string? Message { get; set; }

    /// <summary>A provider needs this restart (not "when nobody is signed in"): it is carried out as soon as the loop runs, still behind the loop guard.</summary>
    [JsonPropertyName("immediate")] public bool Immediate { get; set; }

    [JsonPropertyName("reason")] public string Reason { get; set; } = string.Empty;

    /// <summary>The provider's own dedicated guard bounds this restart (the refreeze completion), so the generic restart-loop guard neither blocks nor counts it.</summary>
    [JsonPropertyName("exempt")] public bool Exempt { get; set; }

    /// <summary>Why the restart has not happened yet: <c>users_signed_in</c> or <c>restart_loop_guard</c>; <c>null</c> = not tried yet.</summary>
    [JsonPropertyName("blocked_by")] public string? BlockedBy { get; set; }
}

/// <summary>A restart the engine wanted to make and could not (blocked by the loop guard): reported as <c>details.pending_restart</c> and the warning <c>restart_pending</c> until the machine restarts.</summary>
public sealed class BlockedRestartInfo
{
    [JsonPropertyName("reason")] public string Reason { get; set; } = string.Empty;

    [JsonPropertyName("blocked_by")] public string BlockedBy { get; set; } = string.Empty;

    [JsonPropertyName("since")] public DateTimeOffset Since { get; set; }
}

/// <summary>Values the session restriction replaced, kept so they can be restored exactly.</summary>
public sealed class SessionRestrictionState
{
    [JsonPropertyName("applied_at")] public DateTimeOffset AppliedAt { get; set; }

    [JsonPropertyName("legal_notice_caption_original")] public string? LegalNoticeCaptionOriginal { get; set; }

    [JsonPropertyName("legal_notice_caption_existed")] public bool LegalNoticeCaptionExisted { get; set; }

    [JsonPropertyName("legal_notice_text_original")] public string? LegalNoticeTextOriginal { get; set; }

    [JsonPropertyName("legal_notice_text_existed")] public bool LegalNoticeTextExisted { get; set; }
}
