using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>Paths of the persistent area of one volume (<c>&lt;volume&gt;\DMSFreeze\</c>, PHASE6_DESIGN.md section 2).</summary>
public static class PersistentAreaPaths
{
    public const string DirectoryName = "DMSFreeze";
    public const string ControlFile = "control.bin";
    public const string OverlayFile = "overlay.bin";
    public const string StateFile = "state.vhdx";
    public const string SpacesDirectoryName = "spaces";
    public const string ManifestFile = "spaces.json";

    public const long ControlFileBytes = 1024L * 1024L;
    public const long StateSpaceBytes = 256L * 1024L * 1024L;
    public const long Mib = 1024L * 1024L;

    /// <summary>Default overlay size of the system volume (a disk overlay), PHASE6_DESIGN.md section 8.</summary>
    public const int DefaultSystemOverlayMb = 4096;

    public const int MinSpaceMb = 64;
    public const int MaxSpaceMb = 1024 * 1024;
    public const int MaxSpacesPerVolume = 8;

    public static string Directory(string volume) => volume.TrimEnd('\\') + "\\" + DirectoryName;

    public static string Control(string volume) => Directory(volume) + "\\" + ControlFile;

    public static string Overlay(string volume) => Directory(volume) + "\\" + OverlayFile;

    public static string State(string volume) => Directory(volume) + "\\" + StateFile;

    public static string SpacesDirectory(string volume) => Directory(volume) + "\\" + SpacesDirectoryName;

    public static string Space(string volume, string id) => SpacesDirectory(volume) + "\\" + id + ".vhdx";

    public static string Manifest(string volume) => SpacesDirectory(volume) + "\\" + ManifestFile;

    /// <summary>Space ids are file names and report keys: 1 to 32 of letters, digits, dash and underscore.</summary>
    public static bool IsValidSpaceId(string? id) =>
        id is { Length: >= 1 and <= 32 } && id.All(c => char.IsAsciiLetterOrDigit(c) || c is '-' or '_') && !string.Equals(id, "state", StringComparison.OrdinalIgnoreCase);
}

/// <summary>One persistent space of a volume (rule <c>persistent_spaces[]</c>, report <c>persistent_spaces[]</c>).</summary>
public sealed record PersistentSpaceDefinition
{
    [JsonPropertyName("id")] public string Id { get; init; } = string.Empty;

    [JsonPropertyName("label")] public string Label { get; init; } = string.Empty;

    [JsonPropertyName("size_mb")] public int SizeMb { get; init; }

    /// <summary>For example <c>P:</c>; <c>null</c> for no letter (hidden).</summary>
    [JsonPropertyName("drive_letter")] public string? DriveLetter { get; init; }

    [JsonPropertyName("hidden")] public bool Hidden { get; init; }

    [JsonIgnore] public MountSpec Mount => DriveLetter is { Length: > 0 } letter && !Hidden ? new MountSpec(letter, null) : MountSpec.Hidden;
}

/// <summary>The spaces of one volume as recorded when they were created (<c>spaces\spaces.json</c> in the persistent area, part of the baseline).</summary>
public sealed class PersistentSpaceManifest
{
    [JsonPropertyName("version")] public int Version { get; set; } = 1;

    [JsonPropertyName("spaces")] public List<PersistentSpaceDefinition> Spaces { get; set; } = new();

    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };

    public byte[] ToBytes() => JsonSerializer.SerializeToUtf8Bytes(this, Options);

    public static PersistentSpaceManifest? TryParse(byte[]? bytes)
    {
        if (bytes is null)
        {
            return null;
        }

        try
        {
            return JsonSerializer.Deserialize<PersistentSpaceManifest>(bytes);
        }
        catch (JsonException)
        {
            return null;
        }
    }
}

/// <summary>What the engine knows about one persistent space or the state space for the report (<c>persistent_spaces[]</c>).</summary>
public sealed record PersistentSpaceStatusEntry(
    string Id,
    string Kind,
    string HostVolume,
    string? Label,
    double? SizeMb,
    string? DriveLetter,
    bool? Hidden,
    string Status);

/// <summary>State of the state space at engine start (<c>providers[native].details.state_space</c>).</summary>
public sealed record StateSpaceInfo(string Status, string? Path, string? MountPath, double? SizeMb, string? Detail, bool MigrationPending)
{
    public const string NotConfigured = "not_configured";
    public const string Attached = "attached";
    public const string Unavailable = "unavailable";

    public static StateSpaceInfo None { get; } = new(NotConfigured, null, null, null, null, false);

    public bool IsUnavailable => Status == Unavailable;
}

/// <summary>Where the readiness facts of the system volume come from (PHASE6_DESIGN.md section 8 / 9). Each member is tri-state: <c>null</c> = unknown.</summary>
public sealed record SystemVolumeReadiness(
    bool? PagingFileOnVolume,
    bool? HibernationEnabled,
    bool? FastStartupEnabled,
    bool? SystemRestoreEnabled,
    bool? DedicatedDumpOnVolume,
    bool? DefragTaskEnabled)
{
    /// <summary>True when every member is confirmed off, false when any is on, <c>null</c> when none is on and something is unknown.</summary>
    public bool? IsReady
    {
        get
        {
            bool?[] all = [PagingFileOnVolume, HibernationEnabled, FastStartupEnabled, SystemRestoreEnabled, DedicatedDumpOnVolume, DefragTaskEnabled];
            if (all.Any(v => v == true))
            {
                return false;
            }

            return all.All(v => v == false) ? true : null;
        }
    }

    /// <summary>Names of the members that are on (for the refusal message).</summary>
    public IReadOnlyList<string> Blocking()
    {
        var list = new List<string>();
        if (PagingFileOnVolume == true) list.Add("a paging file is in use on the system volume");
        if (HibernationEnabled == true) list.Add("hibernation is on (hiberfil.sys)");
        if (FastStartupEnabled == true) list.Add("fast startup is on");
        if (SystemRestoreEnabled == true) list.Add("System Restore is on for the system volume");
        if (DedicatedDumpOnVolume == true) list.Add("a dedicated crash dump file is on the system volume");
        if (DefragTaskEnabled == true) list.Add("the scheduled defragmentation task is enabled");
        return list;
    }

    public IReadOnlyList<string> Unknown()
    {
        var list = new List<string>();
        if (PagingFileOnVolume is null) list.Add("paging_file_on_volume");
        if (HibernationEnabled is null) list.Add("hibernation_enabled");
        if (FastStartupEnabled is null) list.Add("fast_startup_enabled");
        if (SystemRestoreEnabled is null) list.Add("system_restore_enabled");
        if (DedicatedDumpOnVolume is null) list.Add("dedicated_dump_on_volume");
        if (DefragTaskEnabled is null) list.Add("defrag_task_enabled");
        return list;
    }

    /// <summary>The report object (<c>providers[native].details.system_volume_readiness</c>), wire names exactly as in PHASE6_DESIGN.md section 9.</summary>
    public IReadOnlyDictionary<string, object?> ToReport() => new Dictionary<string, object?>
    {
        ["paging_file_on_volume"] = PagingFileOnVolume,
        ["hibernation_enabled"] = HibernationEnabled,
        ["fast_startup_enabled"] = FastStartupEnabled,
        ["system_restore_enabled"] = SystemRestoreEnabled,
        ["dedicated_dump_on_volume"] = DedicatedDumpOnVolume,
        ["defrag_task_enabled"] = DefragTaskEnabled,
    };
}
