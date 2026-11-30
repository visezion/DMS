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
    /// <summary><c>auto</c> or a provider id from <see cref="Dms.Freeze.Core.Providers.ProviderCatalog"/> (<c>uwf</c>, <c>native</c>, <c>vhdx</c>, <c>recovery</c>).</summary>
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

    /// <summary>
    /// Persistent spaces ("ThawSpace"): fixed virtual disks whose content survives restores while the volume around them is frozen. Supported by the
    /// native provider when the driver has <c>pass_through_ranges</c>. The list is complete: a space that is not in it is deleted (thawed only).
    /// </summary>
    [JsonPropertyName("persistent_spaces")] public List<PersistentSpaceConfig> PersistentSpaces { get; set; } = new();

    [JsonPropertyName("disable_fast_startup")] public bool DisableFastStartup { get; set; }

    /// <summary>Applies only when the engine has never had a requested mode.</summary>
    [JsonPropertyName("initial_mode")] public RequestedMode? InitialMode { get; set; }

    /// <summary>
    /// Additive key: set UWF servicing mode for the next session (<c>true</c>) or clear it (<c>false</c>).
    /// <c>null</c> leaves servicing mode untouched.
    /// </summary>
    [JsonPropertyName("servicing_mode")] public bool? ServicingMode { get; set; }

    /// <summary>vhdx provider: free-space thresholds of the host volume. <c>null</c> = the defaults (20480 / 10240 MB).</summary>
    [JsonPropertyName("host_space")] public HostSpaceConfig? HostSpace { get; set; }

    /// <summary>vhdx provider: baseline versions kept for rollback. <c>null</c> = the default (2).</summary>
    [JsonPropertyName("baseline")] public BaselineConfig? Baseline { get; set; }

    public ProtectionConfiguration Clone() =>
        FreezeJson.Deserialize<ProtectionConfiguration>(FreezeJson.Serialize(this))!;
}

/// <summary>The <c>host_space</c> object: <c>critical_free_mb</c> at least 1024 and below <c>warning_free_mb</c>.</summary>
public sealed class HostSpaceConfig
{
    [JsonPropertyName("warning_free_mb")] public long WarningFreeMb { get; set; } = 20480;

    [JsonPropertyName("critical_free_mb")] public long CriticalFreeMb { get; set; } = 10240;

    /// <summary>Size of the reserve file in MB; 0 = off, otherwise 256 to 1048576 (default 4096).</summary>
    [JsonPropertyName("reserve_mb")] public long ReserveMb { get; set; } = 4096;
}

/// <summary>The <c>baseline</c> object: <c>keep_versions</c> 1 to 5.</summary>
public sealed class BaselineConfig
{
    [JsonPropertyName("keep_versions")] public int KeepVersions { get; set; } = 2;
}

/// <summary>One entry of <c>volumes</c> in the configuration.</summary>
public sealed class VolumeConfig
{
    /// <summary>Drive letter with colon, e.g. <c>C:</c>.</summary>
    [JsonPropertyName("volume")] public string Volume { get; set; } = "C:";

    [JsonPropertyName("protect")] public bool Protect { get; set; } = true;

    /// <summary>
    /// Native provider, additive: with <c>protect=false</c>, also remove the persistent layout of this volume (thawed session only). The driver then
    /// runs the volume without it from the next start and the control and overlay files are deleted at that start.
    /// </summary>
    [JsonPropertyName("remove_layout")] public bool RemoveLayout { get; set; }
}

/// <summary>One entry of <c>persistent_spaces</c> in the configuration.</summary>
public sealed class PersistentSpaceConfig
{
    /// <summary>Letters, digits, dash and underscore, 1 to 32 characters; the file name of the space.</summary>
    [JsonPropertyName("id")] public string Id { get; set; } = string.Empty;

    [JsonPropertyName("label")] public string? Label { get; set; }

    /// <summary>64 to 1048576 (1 TiB). A space cannot be resized.</summary>
    [JsonPropertyName("size_mb")] public int SizeMb { get; set; }

    /// <summary>For example <c>P:</c>; <c>null</c> or <c>hidden</c> for a space with no drive letter.</summary>
    [JsonPropertyName("drive_letter")] public string? DriveLetter { get; set; }

    [JsonPropertyName("hidden")] public bool Hidden { get; set; }

    /// <summary>The protected volume that holds the space; default is the system volume (when protected), else the first protected volume.</summary>
    [JsonPropertyName("host_volume")] public string? HostVolume { get; set; }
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
