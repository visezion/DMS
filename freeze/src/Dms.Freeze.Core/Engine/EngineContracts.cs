using System.Text.Json.Serialization;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Engine;

// Request and result types of the engine operations. They double as the argument/result schemas of the local API
// (see freeze/docs/api/LOCAL_ENGINE_API.md). Names are snake_case on the wire (FreezeJson). Unknown request keys are ignored
// so additive changes keep API version 1.

/// <summary>Base of every mutating operation result. <c>replayed</c> is only present when a repeated command id returned the original outcome.</summary>
public abstract class MutationResult
{
    [JsonPropertyName("replayed")]
    [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)]
    public bool? Replayed { get; set; }
}

/// <summary>What happened to a restart that accompanied a command.</summary>
public sealed class RestartOutcome
{
    /// <summary>What the caller asked for.</summary>
    public RestartWhen Requested { get; set; } = RestartWhen.None;

    /// <summary>True when a restart is now scheduled (or the provider's safe restart was started).</summary>
    public bool Scheduled { get; set; }

    public int? DelaySeconds { get; set; }

    /// <summary><c>shutdown</c> or <c>provider</c>.</summary>
    public string? Via { get; set; }

    /// <summary>
    /// Why no restart was scheduled: <c>none_requested</c>, <c>users_signed_in</c> (retried until nobody is signed in),
    /// <c>restart_loop_guard</c>, <c>executor_unavailable</c> or <c>failed</c>.
    /// </summary>
    public string? DeferredReason { get; set; }

    public string? Error { get; set; }
}

/// <summary>Arguments of <c>get_status</c>.</summary>
public sealed class StatusRequest
{
    public bool IncludeEvents { get; set; } = true;

    public int MaxEvents { get; set; } = 100;

    /// <summary>The recovery key is only included when explicitly asked for (the agent does; the console never does).</summary>
    public bool IncludeRecoveryKey { get; set; }

    /// <summary>Bypasses the short provider state cache.</summary>
    public bool Refresh { get; set; }
}

/// <summary>Arguments of <c>set_mode</c>.</summary>
public sealed class SetModeRequest
{
    public RequestedMode Mode { get; set; }

    /// <summary>1-50, required for <c>thawed_restarts</c> and forbidden otherwise.</summary>
    public int? Restarts { get; set; }

    public RestartRequest? Restart { get; set; }

    public string? Reason { get; set; }

    public string? CommandId { get; set; }

    /// <summary>Explicitly start from a clean state after the state file was found corrupt (the old files are kept).</summary>
    public bool RecoverFromCorruptState { get; set; }
}

/// <summary>Result of <c>set_mode</c>. Success means: accepted AND the next session configuration was read back and verified.</summary>
public sealed class SetModeResult : MutationResult
{
    public bool Accepted { get; set; } = true;

    public RequestedMode RequestedMode { get; set; }

    public int? ThawRestartsRemaining { get; set; }

    public long StateRevision { get; set; }

    /// <summary>True: the next session configuration was read back from the provider and matches. Not "effective now".</summary>
    public bool NextSessionVerified { get; set; }

    public bool RestartRequired { get; set; }

    public PendingInfo? Pending { get; set; }

    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Arguments of <c>configure</c>: the <c>workstation_protection</c> config plus optional restart and command id.</summary>
public sealed class ConfigureRequest : ProtectionConfiguration
{
    [JsonPropertyName("restart")] public RestartRequest? Restart { get; set; }

    [JsonPropertyName("command_id")] public string? CommandId { get; set; }

    [JsonPropertyName("recover_from_corrupt_state")] public bool RecoverFromCorruptState { get; set; }
}

/// <summary>Result of <c>configure</c>.</summary>
public sealed class ConfigureResult : MutationResult
{
    public string Provider { get; set; } = string.Empty;

    /// <summary>Human readable list of what was applied.</summary>
    public List<string> Applied { get; set; } = new();

    public List<string> Warnings { get; set; } = new();

    public RequestedMode? RequestedMode { get; set; }

    public long StateRevision { get; set; }

    public bool NextSessionVerified { get; set; }

    public bool RestartRequired { get; set; }

    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Arguments of <c>begin_maintenance</c>.</summary>
public sealed class BeginMaintenanceRequest
{
    public string? MaintenanceId { get; set; }

    /// <summary>1-1440, default 120. The engine enforces <c>started_at + duration</c> even if the agent and server are gone.</summary>
    public int DurationMinutes { get; set; } = 120;

    public bool LockUsers { get; set; }

    /// <summary>Refuse (<c>state_conflict</c>) when somebody is signed in.</summary>
    public bool RequireNoUsers { get; set; }

    public int TasksTotal { get; set; }

    /// <summary>Restart now to enter the thawed session (ignored when the session is already thawed).</summary>
    public RestartRequest? Restart { get; set; }

    /// <summary>What to do about restarting when the deadline passes. Default: <c>if_no_users</c>, 120 s delay.</summary>
    public RestartRequest? OnDeadline { get; set; }

    public string? CommandId { get; set; }
}

/// <summary>Result of <c>begin_maintenance</c>.</summary>
public sealed class BeginMaintenanceResult : MutationResult
{
    public MaintenanceReport Maintenance { get; set; } = new();

    /// <summary>True when the provider confirmed the current session is already thawed (no restart needed).</summary>
    public bool AlreadyThawed { get; set; }

    public bool NextSessionVerified { get; set; }

    public bool RestartRequired { get; set; }

    public long StateRevision { get; set; }

    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Arguments of <c>update_maintenance</c>.</summary>
public sealed class UpdateMaintenanceRequest
{
    public string? MaintenanceId { get; set; }

    public MaintenancePhase? Phase { get; set; }

    public int? TasksTotal { get; set; }

    public int? TasksCompleted { get; set; }

    public string? LastError { get; set; }

    public string? CommandId { get; set; }
}

/// <summary>Result of <c>update_maintenance</c>.</summary>
public sealed class UpdateMaintenanceResult : MutationResult
{
    public MaintenanceReport Maintenance { get; set; } = new();

    public long StateRevision { get; set; }
}

/// <summary>Arguments of <c>end_maintenance</c>.</summary>
public sealed class EndMaintenanceRequest
{
    public string? MaintenanceId { get; set; }

    /// <summary><c>completed</c> (default), <c>failed</c> or <c>cancelled</c>.</summary>
    public string Outcome { get; set; } = "completed";

    public RestartRequest? Restart { get; set; }

    public string? Error { get; set; }

    public string? CommandId { get; set; }
}

/// <summary>Result of <c>end_maintenance</c>.</summary>
public sealed class EndMaintenanceResult : MutationResult
{
    public string MaintenanceId { get; set; } = string.Empty;

    public MaintenancePhase FinalPhase { get; set; }

    /// <summary>The prior mode that was re-requested.</summary>
    public RequestedMode RequestedMode { get; set; }

    public int? ThawRestartsRemaining { get; set; }

    public bool NextSessionVerified { get; set; }

    public bool RestartRequired { get; set; }

    public long StateRevision { get; set; }

    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Arguments of <c>discard_maintenance</c>: throw away what was changed in the maintenance (thawed) session and go back to the protected baseline.</summary>
public sealed class DiscardMaintenanceRequest
{
    /// <summary>When given it must be the active maintenance session; omitted = the active session, or a thawed device without a session.</summary>
    public string? MaintenanceId { get; set; }

    public RestartRequest? Restart { get; set; }

    public string? CommandId { get; set; }
}

/// <summary>Result of <c>discard_maintenance</c>.</summary>
public sealed class DiscardMaintenanceResult : MutationResult
{
    public string? MaintenanceId { get; set; }

    public RequestedMode RequestedMode { get; set; }

    public bool NextSessionVerified { get; set; }

    public bool RestartRequired { get; set; }

    public long StateRevision { get; set; }

    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Arguments of <c>schedule_restart</c>.</summary>
public sealed class ScheduleRestartRequest
{
    public RestartWhen When { get; set; } = RestartWhen.Now;

    public int DelaySeconds { get; set; } = 30;

    public string? Message { get; set; }

    public bool Force { get; set; }

    public string? CommandId { get; set; }
}

/// <summary>Result of <c>schedule_restart</c>.</summary>
public sealed class ScheduleRestartResult : MutationResult
{
    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Result of <c>cancel_restart</c>.</summary>
public sealed class CancelRestartResult
{
    /// <summary>True when a pending shutdown was aborted.</summary>
    public bool Cancelled { get; set; }

    /// <summary>True when a deferred "restart when nobody is signed in" intent was dropped.</summary>
    public bool DeferredIntentCleared { get; set; }
}

/// <summary>Arguments of <c>set_local_password</c>.</summary>
public sealed class SetLocalPasswordRequest
{
    public string PasswordHash { get; set; } = string.Empty;

    public string? CommandId { get; set; }
}

/// <summary>Result of <c>set_local_password</c>.</summary>
public sealed class SetLocalPasswordResult : MutationResult
{
    public bool Configured { get; set; } = true;
}

/// <summary>Arguments of <c>ack_events</c>.</summary>
public sealed class AckEventsRequest
{
    public List<string> Ids { get; set; } = new();
}

/// <summary>Result of <c>ack_events</c>.</summary>
public sealed class AckEventsResult
{
    public int Acked { get; set; }

    public int Remaining { get; set; }
}

/// <summary>Arguments of <c>ack_recovery_key</c>.</summary>
public sealed class AckRecoveryKeyRequest
{
    public string KeyId { get; set; } = string.Empty;
}

/// <summary>Result of <c>ack_recovery_key</c>.</summary>
public sealed class AckRecoveryKeyResult
{
    public bool Acknowledged { get; set; }
}

/// <summary>Arguments of <c>recovery_challenge</c>.</summary>
public sealed class RecoveryChallengeRequest
{
    public string Purpose { get; set; } = string.Empty;
}

/// <summary>Arguments of <c>recovery_redeem</c>.</summary>
public sealed class RecoveryRedeemRequest
{
    public string Challenge { get; set; } = string.Empty;

    public string Code { get; set; } = string.Empty;

    /// <summary>Optional restart to schedule after the effect (for example into the thawed session).</summary>
    public RestartRequest? Restart { get; set; }

    public string? CommandId { get; set; }
}

/// <summary>Arguments of <c>get_events</c>.</summary>
public sealed class GetEventsRequest
{
    public int Limit { get; set; } = 100;

    public bool IncludeAcked { get; set; }
}

/// <summary>An event as returned by <c>get_events</c>, with its delivery state.</summary>
public sealed class EventListItem
{
    public EngineEvent Event { get; set; } = new();

    public bool Acked { get; set; }
}

/// <summary>Result of <c>get_events</c>: the most recent events, oldest first.</summary>
public sealed class GetEventsResult
{
    public List<EventListItem> Events { get; set; } = new();

    /// <summary>Events the server has not acknowledged yet (they are repeated in every protection report until it does).</summary>
    public int UnackedCount { get; set; }
}

/// <summary>Result of <c>recovery_challenge</c>.</summary>
public sealed class RecoveryChallengeResult
{
    /// <summary>Formatted for display: <c>123-456-789</c>.</summary>
    public string Challenge { get; set; } = string.Empty;

    public string Purpose { get; set; } = string.Empty;

    public DateTimeOffset ExpiresAt { get; set; }
}

/// <summary>Result of <c>recovery_redeem</c>.</summary>
public sealed class RecoveryRedeemResult : MutationResult
{
    public string Purpose { get; set; } = string.Empty;

    public bool Accepted { get; set; } = true;

    /// <summary>What the redemption did, for example <c>thawed_for_1_restart</c>.</summary>
    public string Effect { get; set; } = string.Empty;

    /// <summary>For <c>unlock_console_60m</c>: present it as <c>auth.recovery_token</c> on privileged requests.</summary>
    public string? SessionToken { get; set; }

    public DateTimeOffset? SessionExpiresAt { get; set; }

    public RequestedMode? RequestedMode { get; set; }

    public bool NextSessionVerified { get; set; }

    public bool RestartRequired { get; set; }

    public RestartOutcome Restart { get; set; } = new();
}

/// <summary>Arguments of <c>commit_file</c>.</summary>
public sealed class CommitFileRequest
{
    public string Path { get; set; } = string.Empty;
}

/// <summary>Arguments of <c>commit_registry</c>.</summary>
public sealed class CommitRegistryRequest
{
    public string Key { get; set; } = string.Empty;

    public string? Value { get; set; }
}

/// <summary>Result of the commit operations.</summary>
public sealed class CommitResult : MutationResult
{
    public bool Committed { get; set; } = true;

    public string Target { get; set; } = string.Empty;
}

/// <summary>Result of <c>hello</c>.</summary>
public sealed class HelloResult
{
    public string Name { get; set; } = "dms-freeze-engine";

    public string Version { get; set; } = string.Empty;

    public int ApiVersion { get; set; } = 1;

    public string InstallId { get; set; } = string.Empty;

    public string OperatingMode { get; set; } = "standalone";

    public List<string> Operations { get; set; } = new();

    /// <summary>Largest request frame the server accepts.</summary>
    public int MaxRequestBytes { get; set; }

    /// <summary>Whether a local console password is configured (the console prompts only when this is true).</summary>
    public bool PasswordConfigured { get; set; }

    /// <summary>Modes this build can actually enforce.</summary>
    public List<string> SupportedModes { get; set; } = new();
}

/// <summary>Result of <c>diagnostics</c>: the preflight checklist plus events and log tail.</summary>
public sealed class DiagnosticsResult
{
    public List<PreflightCheck> Preflight { get; set; } = new();

    public List<EngineEvent> Events { get; set; } = new();

    public List<string> EngineLogTail { get; set; } = new();

    public ProtectionReport? Report { get; set; }
}

/// <summary>Arguments of <c>diagnostics</c>.</summary>
public sealed class DiagnosticsRequest
{
    public bool IncludeEvents { get; set; } = true;

    public int MaxEvents { get; set; } = 200;

    public bool IncludeLogTail { get; set; } = true;

    public int LogTailLines { get; set; } = 100;
}

/// <summary>One preflight check (<c>status</c> is <c>pass</c>, <c>warn</c> or <c>fail</c>).</summary>
public sealed class PreflightCheck
{
    public string Check { get; set; } = string.Empty;

    public string Status { get; set; } = "pass";

    public string Detail { get; set; } = string.Empty;

    public static PreflightCheck Pass(string check, string detail) => new() { Check = check, Status = "pass", Detail = detail };

    public static PreflightCheck Warn(string check, string detail) => new() { Check = check, Status = "warn", Detail = detail };

    public static PreflightCheck Fail(string check, string detail) => new() { Check = check, Status = "fail", Detail = detail };
}
