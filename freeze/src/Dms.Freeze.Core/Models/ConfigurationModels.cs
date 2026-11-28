using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Models;

/// <summary>
/// The <c>workstation_protection</c> policy rule <c>config</c> object (contract section 3) and the argument of
/// <c>protection_configure</c>. It carries configuration only; it never forces a mode change on an already
/// initialised engine.
/// </summary>
public class ProtectionConfiguration
{
    /// <summary><c>auto</c> | <c>uwf</c> | <c>native</c>.</summary>
    [JsonPropertyName("provider")] public string Provider { get; set; } = "auto";

    [JsonPropertyName("volumes")] public List<VolumeConfig> Volumes { get; set; } = new();

    [JsonPropertyName("overlay")] public OverlayConfig? Overlay { get; set; }

    [JsonPropertyName("file_exclusions")] public List<string> FileExclusions { get; set; } = new();

    [JsonPropertyName("registry_exclusions")] public List<string> RegistryExclusions { get; set; } = new();

    /// <summary>
    /// <c>null</c> (key absent) selects the defaults (<c>dms_agent_state</c>, plus <c>domain_trust</c> on domain joined devices).
    /// An explicit empty list selects no presets.
    /// </summary>
    [JsonPropertyName("exclusion_presets")] public List<string>? ExclusionPresets { get; set; }

    /// <summary>Accepted for schema compatibility; only an empty list is supported by the UWF provider.</summary>
    [JsonPropertyName("persistent_spaces")] public List<JsonElement> PersistentSpaces { get; set; } = new();

    [JsonPropertyName("disable_fast_startup")] public bool DisableFastStartup { get; set; }

    /// <summary>Applies only when the engine has never had a requested mode.</summary>
    [JsonPropertyName("initial_mode")] public RequestedMode? InitialMode { get; set; }

    /// <summary>
    /// Additive key: set UWF servicing mode for the next session (<c>true</c>) or clear it (<c>false</c>).
    /// <c>null</c> leaves servicing mode untouched.
    /// </summary>
    [JsonPropertyName("servicing_mode")] public bool? ServicingMode { get; set; }

    public ProtectionConfiguration Clone() =>
        FreezeJson.Deserialize<ProtectionConfiguration>(FreezeJson.Serialize(this))!;
}

/// <summary>One entry of <c>volumes</c> in the configuration.</summary>
public sealed class VolumeConfig
{
    /// <summary>Drive letter with colon, e.g. <c>C:</c>.</summary>
    [JsonPropertyName("volume")] public string Volume { get; set; } = "C:";

    [JsonPropertyName("protect")] public bool Protect { get; set; } = true;
}

/// <summary>Overlay settings of the configuration.</summary>
public sealed class OverlayConfig
{
    /// <summary><c>ram</c> or <c>disk</c>.</summary>
    [JsonPropertyName("type")] public OverlayType? Type { get; set; }

    [JsonPropertyName("max_size_mb")] public int? MaxSizeMb { get; set; }

    [JsonPropertyName("warning_threshold_mb")] public int? WarningThresholdMb { get; set; }

    [JsonPropertyName("critical_threshold_mb")] public int? CriticalThresholdMb { get; set; }
}

/// <summary>Restart request that may accompany <c>set_mode</c>, <c>configure</c>, maintenance and recovery ops.</summary>
public sealed class RestartRequest
{
    [JsonPropertyName("when")] public RestartWhen When { get; set; } = RestartWhen.None;

    [JsonPropertyName("delay_seconds")] public int DelaySeconds { get; set; }

    [JsonPropertyName("message")] public string? Message { get; set; }

    /// <summary>Bypasses the reboot-loop guard. Honoured only for callers allowed to do so.</summary>
    [JsonPropertyName("force")] public bool Force { get; set; }

    public static RestartRequest None { get; } = new() { When = RestartWhen.None };
}
