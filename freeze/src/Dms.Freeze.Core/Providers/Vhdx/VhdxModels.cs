using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>Which disk of the DMSNative layout Windows is running from (decided by FILE NAME inside the <c>DMSNative</c> folder, never by the full path).</summary>
public enum VhdxSlot
{
    /// <summary>Not a VHDX in DMSNative (a physical install, or an unreadable location).</summary>
    Other,

    /// <summary>A baseline version file (<c>base\*.vhdx</c>) booted directly: read-write, not a production state.</summary>
    Base,

    ChildA,
    ChildB,

    /// <summary>The thaw child T (<c>base\v&lt;N+1&gt;.vhdx</c>, decided with control: <see cref="VhdxControl.ThawVersion"/>).</summary>
    Thaw,

    /// <summary>The refreeze helper R (<c>transition.vhdx</c>).</summary>
    Transition,
}

/// <summary>What the host can say about the running system and the host volume (the real one runs PowerShell; tests script it).</summary>
/// <param name="Readable">False when the facts could not be read at all (everything else is then unknown).</param>
/// <param name="RunningDiskLocation">The boot disk's location as Windows reports it (<c>\Device\HarddiskVolume5\DMSNative\child-a.vhdx</c>); <c>null</c> for a physical disk.</param>
/// <param name="HostRoot">Where the host volume is reachable from the running system: a volume GUID path (<c>\\?\Volume{guid}\</c>) or a drive root. Never assumed to be a drive letter.</param>
/// <param name="HostLetter">The host volume's drive letter as the RUNNING system sees it (<c>E:</c> inside the VHDX OS); <c>null</c> when it has none.</param>
public sealed record VhdxBootFacts(bool Readable, string? RunningDiskLocation, string? HostRoot, string? HostLetter, string? Error = null);

/// <summary>Size and last write time of a file on the host volume.</summary>
public sealed record VhdxFileFact(long Length, DateTimeOffset LastWriteUtc);

/// <summary>
/// The host volume and the running system, behind one interface: boot facts and the few file operations the provider performs on
/// <c>\DMSNative</c>. The real implementation is <see cref="WindowsVhdxHost"/>; tests use an in-memory world that shares its file table with the fake disk service.
/// </summary>
public interface IVhdxHost
{
    Task<VhdxBootFacts> ReadBootFactsAsync(CancellationToken cancellationToken);

    bool FileExists(string path);

    VhdxFileFact? GetFileFact(string path);

    void EnsureDirectory(string path);

    /// <summary>Deletes a file; returns an error text, or <c>null</c> (also when the file was already gone).</summary>
    string? DeleteFile(string path);

    /// <summary>Renames a file on one volume without overwriting. Returns an error text, or <c>null</c>.</summary>
    string? MoveFile(string from, string to);

    byte[]? ReadAllBytes(string path);

    /// <summary>Writes (create or replace) with write-through and flush. Returns an error text, or <c>null</c>.</summary>
    string? WriteAllBytes(string path, byte[] data);

    /// <summary>Allocates a file of <paramref name="sizeBytes"/> that really takes the space (the host-exhaustion reserve). Returns an error text, or <c>null</c>.</summary>
    string? CreateReserve(string path, long sizeBytes) => "not supported by this host";
}

/// <summary>Tunables of the provider (the policy rule's <c>baseline</c> and <c>host_space</c> objects).</summary>
public sealed class VhdxOptions
{
    /// <summary>Baseline versions that can be rolled back to (the current one included): 1 to 5.</summary>
    public int KeepVersions { get; set; } = 2;

    public long WarningFreeMb { get; set; } = 20480;

    public long CriticalFreeMb { get; set; } = 10240;

    /// <summary>The reserve file <c>\DMSNative\reserve.bin</c> in MB (0 = off): released when the host volume falls below the critical level, so that a refreeze or discard still has room.</summary>
    public long ReserveMb { get; set; } = 4096;

    /// <summary>The tamper and integrity check runs at most this often (the engine's verification loop calls more often).</summary>
    public TimeSpan MaintainInterval { get; set; } = TimeSpan.FromMinutes(3);

    /// <summary>A tamper that was repaired stays in the report (as a warning) this long.</summary>
    public TimeSpan TamperReportWindow { get; set; } = TimeSpan.FromHours(24);

    /// <summary>The chain depth from which consolidation is recommended (report only; consolidation itself is a documented TODO).</summary>
    public int ConsolidationRecommendedDepth { get; set; } = 8;

    /// <summary>The boot menu does not wait: the entry that boots next boots at once (students never see a menu).</summary>
    public const int MenuTimeoutSeconds = 0;

    /// <summary>Machine wide Explorer policy that hides drives (one bit per letter, A = bit 0).</summary>
    public const string NoDrivesKey = @"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\Explorer";
    public const string NoDrivesValue = "NoDrives";

    /// <summary>Same key: drives Explorer and file dialogs refuse to open (typing <c>D:\</c> in the address bar), one bit per letter.</summary>
    public const string NoViewOnDriveValue = "NoViewOnDrive";

    public const string RegistryKey = @"HKLM\SYSTEM\CurrentControlSet\Services\FsDepends\Parameters";
    public const string ExpandOnMountValue = "VirtualDiskExpandOnMount";
    public const int ExpandOnMountRequired = 4;
}

/// <summary>
/// The boot-loop guard's memory, <c>\DMSNative\persist\refreeze-loop.json</c> (survives restarts): how often the transition session asked for the "start the new frozen session" restart for one
/// control state and still found itself in the transition session.
/// </summary>
public sealed class RefreezeLoopRecord
{
    public const string FileName = "refreeze-loop.json";

    /// <summary>The control state the count belongs to (current version and frozen child): a new refreeze starts again from zero.</summary>
    [JsonPropertyName("key")] public string Key { get; set; } = string.Empty;

    /// <summary>Restarts requested so far (one per boot of the transition session).</summary>
    [JsonPropertyName("count")] public int Count { get; set; }

    /// <summary>The boot time of the last boot that was counted.</summary>
    [JsonPropertyName("last_boot")] public string? LastBoot { get; set; }

    /// <summary>The guard stopped the restarts and repaired the boot configuration.</summary>
    [JsonPropertyName("tripped")] public bool Tripped { get; set; }

    [JsonPropertyName("repaired")] public bool Repaired { get; set; }

    /// <summary>The boot in which the repair was made (the one restart after the repair is allowed in this boot only).</summary>
    [JsonPropertyName("repair_boot")] public string? RepairBoot { get; set; }

    [JsonPropertyName("tripped_at")] public DateTimeOffset? TrippedAt { get; set; }
}

/// <summary>
/// What the system drive gate did, <c>\DMSNative\persist\system-drive-gate.json</c>: the boot it acted in and how often it asked for the self-recovery (the bound that
/// keeps a failing recovery from looping).
/// </summary>
public sealed class SystemDriveGateRecord
{
    public const string FileName = "system-drive-gate.json";

    [JsonPropertyName("boot")] public string? Boot { get; set; }

    /// <summary>The per-boot counter (<c>PrefetchParameters\BootId</c>) of that boot, when it could be read; it decides "same boot" before the clock does.</summary>
    [JsonPropertyName("boot_id")] public int? BootId { get; set; }

    [JsonPropertyName("attempts")] public int Attempts { get; set; }

    [JsonPropertyName("last_at")] public DateTimeOffset? LastAt { get; set; }

    [JsonPropertyName("outcome")] public string? Outcome { get; set; }
}

/// <summary>The files of the layout on the host volume, built from the host root.</summary>
public sealed class VhdxPaths
{
    public const string RootName = "DMSNative";

    public VhdxPaths(string hostRoot)
    {
        HostRoot = hostRoot;
        Root = Path.Combine(hostRoot, RootName);
        BaseDirectory = Path.Combine(Root, "base");
        PersistDirectory = Path.Combine(Root, "persist");
    }

    public string HostRoot { get; }

    public string Root { get; }

    public string BaseDirectory { get; }

    public string PersistDirectory { get; }

    public string ControlSlot(string slot) => Path.Combine(Root, $"control.{slot}.json");

    public string Child(char which) => Path.Combine(Root, $"child-{char.ToLowerInvariant(which)}.vhdx");

    /// <summary>The thaw child T for version <paramref name="n"/>: created DIRECTLY at its final path, next to its parent. A disk that is part of a chain is never moved or renamed (its parent locator is relative).</summary>
    public string ThawFile(int n) => Path.Combine(BaseDirectory, VersionFileName(n));

    public string Transition => Path.Combine(Root, "transition.vhdx");

    public string Version(VhdxVersion version) => Path.Combine(BaseDirectory, version.File);

    /// <summary>File name of baseline version <paramref name="n"/>: <c>base-v1.vhdx</c>, then <c>v2.vhdx</c>, ...</summary>
    public static string VersionFileName(int n) => n == 1 ? "base-v1.vhdx" : $"v{n}.vhdx";

    /// <summary>The contract's wire name of a slot: <c>child_a</c>, <c>child_b</c>, <c>thaw</c>, <c>transition</c>, <c>base</c>, <c>other</c>.</summary>
    public static string Wire(VhdxSlot slot) => slot switch
    {
        VhdxSlot.ChildA => "child_a",
        VhdxSlot.ChildB => "child_b",
        VhdxSlot.Thaw => "thaw",
        VhdxSlot.Transition => "transition",
        VhdxSlot.Base => "base",
        _ => "other",
    };

    /// <summary>The BCD path (<c>\DMSNative\child-a.vhdx</c>) of a file inside the layout; the drive letter is applied by the caller.</summary>
    public static string BcdPath(string relativeUnderRoot) => @"\" + RootName + @"\" + relativeUnderRoot.TrimStart('\\');

    /// <summary>Classifies a disk location by file name within the DMSNative folder (lab fact: the volume part of the path differs between the host and the VHDX OS).</summary>
    public static VhdxSlot Classify(string? location)
    {
        if (string.IsNullOrWhiteSpace(location))
        {
            return VhdxSlot.Other;
        }

        string[] segments = location.Split(['\\', '/'], StringSplitOptions.RemoveEmptyEntries);
        int root = Array.FindIndex(segments, s => string.Equals(s, RootName, StringComparison.OrdinalIgnoreCase));
        if (root < 0 || root == segments.Length - 1 || !segments[^1].EndsWith(".vhdx", StringComparison.OrdinalIgnoreCase))
        {
            return VhdxSlot.Other;
        }

        string[] below = segments[(root + 1)..];
        string name = below[^1].ToLowerInvariant();
        if (below.Length == 1)
        {
            return name switch
            {
                "child-a.vhdx" => VhdxSlot.ChildA,
                "child-b.vhdx" => VhdxSlot.ChildB,
                "transition.vhdx" => VhdxSlot.Transition,
                _ => VhdxSlot.Other,
            };
        }

        return below.Length == 2 && string.Equals(below[0], "base", StringComparison.OrdinalIgnoreCase) ? VhdxSlot.Base : VhdxSlot.Other;
    }
}

/// <summary>One baseline version: a file in <c>base\</c> and the version it is a child of (<c>null</c> for the first).</summary>
public sealed class VhdxVersion
{
    [JsonPropertyName("n")] public int N { get; set; }

    [JsonPropertyName("file")] public string File { get; set; } = string.Empty;

    [JsonPropertyName("parent")] public int? Parent { get; set; }

    [JsonPropertyName("created_at")] public DateTimeOffset CreatedAt { get; set; }

    /// <summary>VirtDisk identifier recorded when the version was sealed (<c>null</c> = not recorded yet).</summary>
    [JsonPropertyName("identifier")] public string? Identifier { get; set; }

    [JsonPropertyName("length")] public long? Length { get; set; }

    [JsonPropertyName("last_write")] public DateTimeOffset? LastWrite { get; set; }
}

/// <summary>Where the engine is in a thaw / refreeze cycle. CONTROL IS THE INTENT; the BCD is converged to it.</summary>
public static class VhdxPhase
{
    /// <summary>Frozen (default entry = frozen child), nothing pending.</summary>
    public const string Idle = "idle";

    /// <summary>T was created and the default points at it; the thawed session has not started yet.</summary>
    public const string ThawPending = "thaw_pending";

    /// <summary>Running (or next booting) on T.</summary>
    public const string Thawed = "thawed";

    /// <summary>R exists, the default points at it; the second refreeze step runs in R.</summary>
    public const string RefreezePending = "refreeze_pending";
}

/// <summary><c>control.json</c> (two slots + checksum): the single record of the layout and of what the BCD must say.</summary>
public sealed class VhdxControl
{
    [JsonPropertyName("schema")] public int Schema { get; set; } = 1;

    /// <summary><c>frozen</c> or <c>thawed</c>: what the NEXT session must be.</summary>
    [JsonPropertyName("mode")] public string Mode { get; set; } = "frozen";

    [JsonPropertyName("phase")] public string Phase { get; set; } = VhdxPhase.Idle;

    [JsonPropertyName("thaw_restarts")] public int? ThawRestarts { get; set; }

    [JsonPropertyName("current_version")] public int CurrentVersion { get; set; } = 1;

    [JsonPropertyName("versions")] public List<VhdxVersion> Versions { get; set; } = new();

    /// <summary><c>a</c> or <c>b</c>: the child the frozen entry must point at (the one the NEXT frozen boot uses).</summary>
    [JsonPropertyName("frozen_child")] public string FrozenChild { get; set; } = "a";

    [JsonPropertyName("entry_frozen")] public string? EntryFrozen { get; set; }

    [JsonPropertyName("entry_thaw")] public string? EntryThaw { get; set; }

    [JsonPropertyName("entry_transition")] public string? EntryTransition { get; set; }

    /// <summary>The loader entry the three engine entries were copied from (kept untouched as the manual fallback).</summary>
    [JsonPropertyName("entry_original")] public string? EntryOriginal { get; set; }

    /// <summary>
    /// The version number of the thaw child T (its file is <c>base\v&lt;n&gt;.vhdx</c>, created there directly and never moved). Set while a thaw is pending or running;
    /// cleared when T is promoted (a control change only). Still set when the phase is back to <c>idle</c> means the thaw was abandoned and the file is deleted at the next frozen start.
    /// </summary>
    [JsonPropertyName("thaw_version")] public int? ThawVersion { get; set; }

    [JsonPropertyName("keep_versions")] public int KeepVersions { get; set; } = 2;

    [JsonPropertyName("last_rotation_at")] public DateTimeOffset? LastRotationAt { get; set; }

    [JsonPropertyName("last_rotation_ms")] public long? LastRotationMs { get; set; }

    [JsonPropertyName("last_rotation_error")] public string? LastRotationError { get; set; }

    [JsonPropertyName("tamper_repaired_at")] public DateTimeOffset? TamperRepairedAt { get; set; }

    [JsonPropertyName("tamper_detail")] public string? TamperDetail { get; set; }

    /// <summary>When child A was last created (UTC). The child's own System event log has no "operating system started" event after this time until it is booted.</summary>
    [JsonPropertyName("child_a_prepared_at")] public DateTimeOffset? ChildAPreparedAt { get; set; }

    /// <summary>When child B was last created (UTC).</summary>
    [JsonPropertyName("child_b_prepared_at")] public DateTimeOffset? ChildBPreparedAt { get; set; }

    /// <summary>The frozen child (<c>a</c>/<c>b</c>) the last engine start in a frozen session ran from; <c>null</c> after any other session. Used to notice a child that boots twice.</summary>
    [JsonPropertyName("session_child")] public string? SessionChild { get; set; }

    /// <summary>The baseline version of that session.</summary>
    [JsonPropertyName("session_version")] public int? SessionVersion { get; set; }

    /// <summary>The boot time (round-trip format) of that session, to tell a restart of the engine inside it from a later boot.</summary>
    [JsonPropertyName("session_boot")] public string? SessionBoot { get; set; }

    /// <summary>The Windows per-boot counter of that session (<c>BootId</c> in the child's own SYSTEM hive); <c>null</c> when it could not be read.</summary>
    [JsonPropertyName("session_boot_id")] public int? SessionBootId { get; set; }

    /// <summary>True when that session started in a child that an earlier session had already used (the freeze of the earlier session was not completed by a rotation).</summary>
    [JsonPropertyName("session_child_reused")] public bool? SessionChildReused { get; set; }

    [JsonPropertyName("updated_at")] public DateTimeOffset UpdatedAt { get; set; }

    public VhdxVersion? Current => Versions.FirstOrDefault(v => v.N == CurrentVersion);

    public VhdxVersion? Find(int n) => Versions.FirstOrDefault(v => v.N == n);

    /// <summary>The chain from the current version up to the root (current first).</summary>
    public IReadOnlyList<VhdxVersion> Chain(int? from = null)
    {
        var chain = new List<VhdxVersion>();
        VhdxVersion? v = Find(from ?? CurrentVersion);
        while (v is not null && chain.Count < 64)
        {
            chain.Add(v);
            v = v.Parent is { } p ? Find(p) : null;
        }

        return chain;
    }

    public static char Other(string child) => child == "a" ? 'b' : 'a';
}
