using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Models;

/// <summary>
/// The protection report (contract section 2, schema <c>dms.protection-report.v1</c>). Property names are pinned
/// with <see cref="JsonPropertyNameAttribute"/> because this is the wire contract with the DMS server.
/// Unknown values are <c>null</c>, never a default that could be mistaken for a confirmed state.
/// </summary>
public sealed class ProtectionReport
{
    public const string SchemaId = "dms.protection-report.v1";

    [JsonPropertyName("schema")] public string Schema { get; set; } = SchemaId;
    [JsonPropertyName("collected_at")] public DateTimeOffset CollectedAt { get; set; }
    [JsonPropertyName("source")] public ReportSource Source { get; set; }
    [JsonPropertyName("engine")] public EngineInfo Engine { get; set; } = new();
    [JsonPropertyName("active_provider")] public string? ActiveProvider { get; set; }
    [JsonPropertyName("providers")] public List<ProviderReport> Providers { get; set; } = new();
    [JsonPropertyName("requested_mode")] public RequestedMode? RequestedMode { get; set; }
    [JsonPropertyName("effective_state")] public EffectiveState EffectiveState { get; set; } = EffectiveState.Unknown;
    [JsonPropertyName("restart_required")] public bool RestartRequired { get; set; }
    [JsonPropertyName("pending")] public PendingInfo? Pending { get; set; }
    [JsonPropertyName("thaw_restarts_remaining")] public int? ThawRestartsRemaining { get; set; }
    [JsonPropertyName("maintenance")] public MaintenanceReport? Maintenance { get; set; }
    [JsonPropertyName("volumes")] public List<VolumeReport> Volumes { get; set; } = new();
    [JsonPropertyName("overlay")] public OverlayReport? Overlay { get; set; }
    [JsonPropertyName("exclusions")] public ExclusionsReport Exclusions { get; set; } = new();
    [JsonPropertyName("persistent_spaces")] public List<PersistentSpaceReport> PersistentSpaces { get; set; } = new();
    [JsonPropertyName("compatibility")] public CompatibilityReport Compatibility { get; set; } = new();
    [JsonPropertyName("recovery_key")] public RecoveryKeyReport? RecoveryKey { get; set; }
    [JsonPropertyName("events")] public List<EngineEvent> Events { get; set; } = new();
    [JsonPropertyName("errors")] public List<ReportError> Errors { get; set; } = new();
    [JsonPropertyName("state_revision")] public long? StateRevision { get; set; }

    /// <summary>Additive: the vhdx provider's boot facts (absent for other providers).</summary>
    [JsonPropertyName("boot")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public BootReport? Boot { get; set; }
}

/// <summary><c>engine</c> object of the report.</summary>
public sealed class EngineInfo
{
    [JsonPropertyName("installed")] public bool Installed { get; set; }
    [JsonPropertyName("reachable")] public bool Reachable { get; set; }
    [JsonPropertyName("version")] public string? Version { get; set; }
    [JsonPropertyName("api_version")] public int? ApiVersion { get; set; }
    [JsonPropertyName("install_id")] public string? InstallId { get; set; }
    [JsonPropertyName("operating_mode")] public string? OperatingMode { get; set; }
}

/// <summary>One entry of <c>providers[]</c>.</summary>
public sealed class ProviderReport
{
    [JsonPropertyName("id")] public string Id { get; set; } = string.Empty;
    [JsonPropertyName("available")] public bool Available { get; set; }
    [JsonPropertyName("reason")] public ProviderReason Reason { get; set; }
    [JsonPropertyName("details")] public Dictionary<string, object?> Details { get; set; } = new();
}

/// <summary><c>pending</c>: what the next boot will apply.</summary>
public sealed class PendingInfo
{
    [JsonPropertyName("mode")] public RequestedMode Mode { get; set; }
    [JsonPropertyName("reason")] public string Reason { get; set; } = string.Empty;
}

/// <summary><c>maintenance</c> object (present only while a session is active).</summary>
public sealed class MaintenanceReport
{
    [JsonPropertyName("id")] public string Id { get; set; } = string.Empty;
    [JsonPropertyName("phase")] public MaintenancePhase Phase { get; set; }
    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }
    [JsonPropertyName("deadline_at")] public DateTimeOffset DeadlineAt { get; set; }
    [JsonPropertyName("tasks_total")] public int TasksTotal { get; set; }
    [JsonPropertyName("tasks_completed")] public int TasksCompleted { get; set; }
    [JsonPropertyName("last_error")] public string? LastError { get; set; }
}

/// <summary>One entry of <c>volumes[]</c>. <c>protected_*</c> are tri-state: <c>null</c> means unknown.</summary>
public sealed class VolumeReport
{
    [JsonPropertyName("volume")] public string Volume { get; set; } = string.Empty;
    [JsonPropertyName("protected_current")] public bool? ProtectedCurrent { get; set; }
    [JsonPropertyName("protected_next")] public bool? ProtectedNext { get; set; }
    [JsonPropertyName("filesystem")] public string? Filesystem { get; set; }
    [JsonPropertyName("size_bytes")] public long? SizeBytes { get; set; }
    [JsonPropertyName("free_bytes")] public long? FreeBytes { get; set; }

    // Native provider only (additive; omitted for UWF). See INTEGRATION_CONTRACT section 2 (amended).
    [JsonPropertyName("instance_id")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? InstanceId { get; set; }
    [JsonPropertyName("driver_state")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? DriverState { get; set; }
    [JsonPropertyName("overlay_max_mb")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public double? OverlayMaxMb { get; set; }
    [JsonPropertyName("overlay_used_mb")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public double? OverlayUsedMb { get; set; }
    [JsonPropertyName("overlay_status")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? OverlayStatus { get; set; }
    [JsonPropertyName("writes_redirected")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public long? WritesRedirected { get; set; }
    [JsonPropertyName("writes_failed")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public long? WritesFailed { get; set; }
    [JsonPropertyName("reads_served")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public long? ReadsServed { get; set; }
    [JsonPropertyName("last_error")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? LastError { get; set; }

    // Native provider, protocol 3 (additive, PHASE6_DESIGN.md section 9; omitted when the driver did not report them).
    [JsonPropertyName("is_system")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public bool? IsSystem { get; set; }
    [JsonPropertyName("overlay_type")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? OverlayType { get; set; }
    [JsonPropertyName("session_mode")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? SessionMode { get; set; }
    [JsonPropertyName("next_mode")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? NextMode { get; set; }
    [JsonPropertyName("thaw_restarts_remaining")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public int? ThawRestartsRemaining { get; set; }
    [JsonPropertyName("control_status")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? ControlStatus { get; set; }
    [JsonPropertyName("overlay_encrypted")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public bool? OverlayEncrypted { get; set; }
    [JsonPropertyName("pass_through_mb")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public double? PassThroughMb { get; set; }
    [JsonPropertyName("layout_valid")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public bool? LayoutValid { get; set; }
}

/// <summary>
/// <c>overlay</c> object. Values describe the CURRENT session (what is in force); <c>next_*</c> are additive
/// keys that appear only when the next session differs.
/// </summary>
public sealed class OverlayReport
{
    [JsonPropertyName("type")] public string? Type { get; set; }
    [JsonPropertyName("max_size_mb")] public int? MaxSizeMb { get; set; }
    [JsonPropertyName("used_mb")] public double? UsedMb { get; set; }
    [JsonPropertyName("available_mb")] public double? AvailableMb { get; set; }
    [JsonPropertyName("warning_threshold_mb")] public int? WarningThresholdMb { get; set; }
    [JsonPropertyName("critical_threshold_mb")] public int? CriticalThresholdMb { get; set; }
    [JsonPropertyName("status")] public OverlayStatus Status { get; set; } = OverlayStatus.Unknown;
    [JsonPropertyName("next_type")] public string? NextType { get; set; }
    [JsonPropertyName("next_max_size_mb")] public int? NextMaxSizeMb { get; set; }
}

/// <summary>
/// <c>exclusions</c> object: <c>files</c>/<c>registry</c> are the CONFIGURED (next session) lists;
/// <c>files_current</c>/<c>registry_current</c> (additive) are what is in force in the current session.
/// </summary>
public sealed class ExclusionsReport
{
    [JsonPropertyName("files")] public List<string> Files { get; set; } = new();
    [JsonPropertyName("registry")] public List<string> Registry { get; set; } = new();
    [JsonPropertyName("files_current")] public List<string>? FilesCurrent { get; set; }
    [JsonPropertyName("registry_current")] public List<string>? RegistryCurrent { get; set; }

    /// <summary>
    /// Directories the active provider keeps durable across a restart without a write-filter exclusion (the vhdx and native providers redirect them
    /// into the host volume or the state space) and has verified in force now (additive, engine 0.7.5). Empty when there are none;
    /// <c>null</c> (omitted) when the provider state could not be read, and from engines before 0.7.5.
    /// </summary>
    [JsonPropertyName("durable_paths_current")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public List<string>? DurablePathsCurrent { get; set; }
}

/// <summary>One entry of <c>persistent_spaces[]</c>.</summary>
public sealed class PersistentSpaceReport
{
    [JsonPropertyName("id")] public string Id { get; set; } = string.Empty;
    [JsonPropertyName("label")] public string? Label { get; set; }
    [JsonPropertyName("drive_letter")] public string? DriveLetter { get; set; }
    [JsonPropertyName("size_mb")] public double? SizeMb { get; set; }
    [JsonPropertyName("hidden")] public bool? Hidden { get; set; }
    [JsonPropertyName("status")] public PersistentSpaceStatus Status { get; set; }

    /// <summary>The protected volume that holds the space (additive).</summary>
    [JsonPropertyName("host_volume")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? HostVolume { get; set; }

    /// <summary><c>user</c> (a persistent space) or <c>state</c> (the state space of the engine and the agent) (additive).</summary>
    [JsonPropertyName("kind")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? Kind { get; set; }
}

/// <summary><c>compatibility</c> object. Every field is best effort and <c>null</c> when unknown.</summary>
public sealed class CompatibilityReport
{
    [JsonPropertyName("os_caption")] public string? OsCaption { get; set; }
    [JsonPropertyName("edition_id")] public string? EditionId { get; set; }
    [JsonPropertyName("build")] public string? Build { get; set; }
    [JsonPropertyName("architecture")] public string? Architecture { get; set; }
    [JsonPropertyName("firmware")] public FirmwareType? Firmware { get; set; }
    [JsonPropertyName("secure_boot")] public bool? SecureBoot { get; set; }
    [JsonPropertyName("bitlocker")] public Dictionary<string, string>? Bitlocker { get; set; }
    [JsonPropertyName("fast_startup_enabled")] public bool? FastStartupEnabled { get; set; }
    [JsonPropertyName("hibernation_enabled")] public bool? HibernationEnabled { get; set; }
    [JsonPropertyName("domain_joined")] public bool? DomainJoined { get; set; }
}

/// <summary>
/// <c>recovery_key</c>: present ONLY until the server acknowledges it. Never logged by either side.
/// </summary>
public sealed class RecoveryKeyReport
{
    [JsonPropertyName("key_id")] public string KeyId { get; set; } = string.Empty;
    [JsonPropertyName("secret_b64")] public string SecretB64 { get; set; } = string.Empty;
}

/// <summary>One entry of <c>events[]</c> (also the persisted event record).</summary>
public sealed class EngineEvent
{
    [JsonPropertyName("id")] public string Id { get; set; } = string.Empty;
    [JsonPropertyName("type")] public string Type { get; set; } = string.Empty;
    [JsonPropertyName("severity")] public EventSeverity Severity { get; set; }
    [JsonPropertyName("occurred_at")] public DateTimeOffset OccurredAt { get; set; }
    [JsonPropertyName("details")] public Dictionary<string, object?> Details { get; set; } = new();
}

/// <summary>One entry of <c>errors[]</c>. <c>severity</c> is <c>warning</c> or <c>critical</c>.</summary>
public sealed class ReportError
{
    [JsonPropertyName("code")] public string Code { get; set; } = string.Empty;
    [JsonPropertyName("message")] public string Message { get; set; } = string.Empty;
    [JsonPropertyName("severity")] public EventSeverity Severity { get; set; } = EventSeverity.Warning;
}
