using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>What the provisioning needs from the machine it runs on (the service OS or a recovery environment), beyond the interfaces the provider already uses.</summary>
public interface IProvisionHost
{
    /// <summary>The volume GUID path of a drive (<c>\\?\Volume{guid}\</c>), or <c>null</c> when it cannot be read.</summary>
    Task<string?> GetVolumeGuidPathAsync(string driveLetter, CancellationToken cancellationToken);

    /// <summary>True when the file cannot be opened exclusively (attached, booted, or opened by a process).</summary>
    bool IsFileInUse(string path);

    /// <summary>The <c>.vhdx</c> files directly inside a directory (empty when it does not exist).</summary>
    IReadOnlyList<string> ListVhdx(string directory);
}

/// <summary>A baseline mounted offline: the root of its Windows volume (a folder the volume is mounted at), or an error.</summary>
public sealed record OfflineSession(string? WindowsRoot, string? Error)
{
    public bool Ok => Error is null && WindowsRoot is not null;
}

/// <summary>
/// An offline baseline: attached without booting it, its Windows volume mounted at a folder, its SYSTEM hive loadable. Real: VirtDisk attach, the Storage
/// module for the mount, <c>reg.exe load/add/unload</c> with retries. Tests: a fake over an in-memory registry and directory table.
/// </summary>
public interface IOfflineImage
{
    Task<OfflineSession> OpenAsync(string vhdPath, CancellationToken cancellationToken);

    /// <summary>Sets a DWORD under <c>HKLM\SYSTEM\ControlSet00N\<paramref name="keyBelowControlSet"/></c> of the offline SYSTEM hive (the current control set), verified by readback.</summary>
    Task<string?> SetSystemDwordAsync(OfflineSession session, string keyBelowControlSet, string name, int value, CancellationToken cancellationToken);

    /// <summary>Reads a DWORD under <c>HKLM\SYSTEM\ControlSet00N\<paramref name="keyBelowControlSet"/></c> of the offline SYSTEM hive (the current control set): <c>null</c> when the value does not exist.</summary>
    Task<(int? Value, string? Error)> ReadSystemDwordAsync(OfflineSession session, string keyBelowControlSet, string name, CancellationToken cancellationToken);

    /// <summary>Deletes a value under the current control set of the offline SYSTEM hive (no error when it does not exist), verified by readback.</summary>
    Task<string?> DeleteSystemValueAsync(OfflineSession session, string keyBelowControlSet, string name, CancellationToken cancellationToken);

    /// <summary>
    /// Replaces every value of <c>HKLM\SYSTEM\MountedDevices</c> in the offline SYSTEM hive with exactly two drive letters: the baseline's Windows
    /// partition <c>C:</c> and the host partition (<paramref name="hostVolumeRoot"/>, a volume GUID path) <c>D:</c>, both by GPT partition id.
    /// A captured image carries the source PC's mapping (<c>\DosDevices\C:</c> to the physical partition): left in, the VHDX booted as D: (E-lab-5);
    /// with the key only emptied, the host partition got no letter, so the frozen entry could not be re-pointed and Windows had no paging file.
    /// </summary>
    Task<string?> SetMountedDevicesAsync(OfflineSession session, string hostVolumeRoot, CancellationToken cancellationToken);

    /// <summary>
    /// Hides the host drive (D:, see <see cref="SetMountedDevicesAsync"/>) from users in the baseline's offline SOFTWARE hive: the drive's bit in the Explorer
    /// policies <c>NoDrives</c> (not shown) and <c>NoViewOnDrive</c> (not opened from Explorer or file dialogs). The system keeps the letter.
    /// </summary>
    Task<string?> HideHostDriveAsync(OfflineSession session, CancellationToken cancellationToken);

    /// <summary>Unmounts, detaches and verifies it is detached. Always called after <see cref="OpenAsync"/>.</summary>
    Task<string?> CloseAsync(OfflineSession session, string vhdPath, CancellationToken cancellationToken);
}

/// <summary>What <c>dmsfreeze vhdx provision</c> was asked to do.</summary>
public sealed record ProvisionRequest
{
    public required string BasePath { get; init; }

    /// <summary>The host volume letter (<c>E:</c>); default: the volume of the base file.</summary>
    public string? HostVolume { get; init; }

    public int KeepVersions { get; init; } = 2;

    public bool DryRun { get; init; }

    /// <summary>The BCD loader entry the three DMS entries are copied from; default: the entry the service OS is running.</summary>
    public string? SourceEntry { get; init; }

    /// <summary>A folder with the engine and agent install files, copied into the baseline (<c>ProgramData\DMS\Setup</c>). Optional.</summary>
    public string? StageDirectory { get; init; }

    /// <summary>
    /// Whether the baseline belongs to a domain-joined PC (its machine account password must then not change, see <see cref="DomainTrust"/>). <c>null</c>: ask this PC
    /// (the provisioning runs in the physical Windows the baseline was copied from). The image path passes <c>false</c>: the image is not joined yet.
    /// </summary>
    public bool? DomainJoined { get; init; }
}

/// <summary>
/// A frozen PC returns to its baseline at every restart, so the machine account password Windows changes every 30 days would be forgotten and the domain trust would
/// break ("trust relationship failed"). On a domain-joined PC the baseline therefore gets <c>Netlogon\Parameters\DisablePasswordChange = 1</c>.
/// </summary>
public static class DomainTrust
{
    public const string KeyBelowControlSet = @"Services\Netlogon\Parameters";

    public const string ValueName = "DisablePasswordChange";
}

/// <summary>What the offline preparation did about <see cref="DomainTrust"/>, so that <c>--undo</c> puts back only what DMS changed.</summary>
public sealed class DomainPasswordChangeRecord
{
    /// <summary>The value before DMS touched it; <c>null</c> when it did not exist.</summary>
    [JsonPropertyName("previous")] public int? Previous { get; set; }

    /// <summary>True when DMS wrote the 1; false when the baseline already had it (nothing to undo).</summary>
    [JsonPropertyName("dms_set")] public bool DmsSet { get; set; }
}

/// <summary>One step of a provisioning: <c>done</c> (already so), <c>planned</c> (dry run), <c>performed</c>, <c>skipped</c>, <c>failed</c>.</summary>
public sealed record ProvisionStep(string Name, string Status, string Detail);

public sealed class ProvisionResult
{
    public bool Ok => Error is null;

    public bool DryRun { get; init; }

    public string? Error { get; init; }

    public List<ProvisionStep> Steps { get; } = new();

    /// <summary>True when the baseline has <c>DisablePasswordChange = 1</c> (set by DMS or already there), so that the domain trust survives the restores.</summary>
    public bool DomainPasswordChangeDisabled { get; set; }
}

/// <summary>What provisioning changed, so that <c>--undo</c> can put the boot configuration back. Kept at <c>\DMSNative\provision.json</c>.</summary>
public sealed class ProvisionRecord
{
    [JsonPropertyName("host_volume")] public string HostVolume { get; set; } = string.Empty;

    [JsonPropertyName("provisioned_at")] public DateTimeOffset At { get; set; }

    [JsonPropertyName("moved_from")] public string? MovedFrom { get; set; }

    [JsonPropertyName("source_entry")] public string? SourceEntry { get; set; }

    [JsonPropertyName("previous_default")] public string? PreviousDefault { get; set; }

    [JsonPropertyName("previous_timeout")] public int? PreviousTimeout { get; set; }

    /// <summary>The boot menu's display order before provisioning (restored by <c>--undo</c>, minus entries that no longer exist).</summary>
    [JsonPropertyName("previous_display_order")] public List<string>? PreviousDisplayOrder { get; set; }

    [JsonPropertyName("entry_frozen")] public string? EntryFrozen { get; set; }

    [JsonPropertyName("entry_thaw")] public string? EntryThaw { get; set; }

    [JsonPropertyName("entry_transition")] public string? EntryTransition { get; set; }

    [JsonPropertyName("offline_prepared")] public bool OfflinePrepared { get; set; }

    /// <summary>Set when the baseline was prepared for a domain-joined PC (written BEFORE the value, so an interrupted run never loses the previous value).</summary>
    [JsonPropertyName("domain_password_change")] public DomainPasswordChangeRecord? DomainPasswordChange { get; set; }

    /// <summary>The identifier of the baseline when it was sealed (after the offline preparation).</summary>
    [JsonPropertyName("sealed_identifier")] public string? SealedIdentifier { get; set; }
}

/// <summary>
/// <c>dmsfreeze vhdx provision</c>: builds the DMSNative layout around an existing baseline VHDX from a Windows that is NOT booted from it (the service OS today, a
/// recovery environment later), because the engine cannot create the first frozen child from a directly booted baseline (a differencing child of an open read-write
/// disk fails). Every step checks whether it is already done, so a re-run after any interruption continues; the order makes the baseline's last modification (the offline
/// preparation) come BEFORE it is sealed and before any child records its identifier. Nothing is ever deleted from the base; undo never touches it.
/// </summary>
public sealed class VhdxProvisioner
{
    private static readonly JsonSerializerOptions Json = new() { WriteIndented = true };

    private readonly IBootConfigurationStore _bcd;
    private readonly IDifferencingDiskService _disks;
    private readonly IVirtualDiskService _virtualDisks;
    private readonly IVhdxHost _host;
    private readonly IProvisionHost _provisionHost;
    private readonly IOfflineImage _offline;
    private readonly IStateDirectoryOps _directories;
    private readonly ISystemInfo _systemInfo;
    private readonly IClock _clock;
    private readonly VhdxOptions _options;
    private readonly VhdxSessionManager? _status;
    private readonly IHostSecurity? _hostSecurity;
    private readonly string _engineRootInImage;
    private readonly string _agentStateInImage;

    public VhdxProvisioner(
        IBootConfigurationStore bcd, IDifferencingDiskService disks, IVirtualDiskService virtualDisks, IVhdxHost host, IProvisionHost provisionHost, IOfflineImage offline,
        IStateDirectoryOps directories, ISystemInfo systemInfo, IClock clock, VhdxOptions options, VhdxSessionManager? statusManager = null, IHostSecurity? hostSecurity = null)
    {
        _hostSecurity = hostSecurity;
        _bcd = bcd;
        _disks = disks;
        _virtualDisks = virtualDisks;
        _host = host;
        _provisionHost = provisionHost;
        _offline = offline;
        _directories = directories;
        _systemInfo = systemInfo;
        _clock = clock;
        _options = options;
        _status = statusManager;
        _engineRootInImage = Path.Combine("ProgramData", "DMS", "Freeze");
        _agentStateInImage = Path.Combine("ProgramData", "DMS", "Agent", "state");
    }

    /// <summary>The boot menu does not wait and shows only the entry that boots next.</summary>
    public const int MenuTimeoutSeconds = VhdxOptions.MenuTimeoutSeconds;

    private static string RecordPath(VhdxPaths paths) => Path.Combine(paths.Root, "provision.json");

    // ------------------------------------------------------------------------------------------------------------------------
    // provision
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<ProvisionResult> ProvisionAsync(ProvisionRequest request, CancellationToken cancellationToken)
    {
        var result = new ProvisionResult { DryRun = request.DryRun };
        string Fail(string step, string detail)
        {
            result.Steps.Add(new ProvisionStep(step, "failed", detail));
            return detail;
        }

        bool dry = request.DryRun;
        string source = request.BasePath.Trim();

        // ---- 1. preconditions (read only) ----
        if (!dry && !_systemInfo.IsProcessElevated())
        {
            return Failed(result, Fail("preconditions", "this command needs an elevated prompt"));
        }

        if (!source.EndsWith(".vhdx", StringComparison.OrdinalIgnoreCase) || !Path.IsPathRooted(source))
        {
            return Failed(result, Fail("preconditions", "--base must be the full path of an existing .vhdx file"));
        }

        string? letter = NormalizeLetter(request.HostVolume) ?? NormalizeLetter(Path.GetPathRoot(source));
        if (letter is null)
        {
            return Failed(result, Fail("preconditions", "the host volume could not be determined; pass --host-volume <letter>"));
        }

        var paths = new VhdxPaths(letter + @"\");
        string layoutBase = Path.Combine(paths.BaseDirectory, VhdxPaths.VersionFileName(1));
        if (!_host.FileExists(source) && _host.FileExists(layoutBase))
        {
            // An earlier run moved it: continue from the layout.
            source = layoutBase;
        }

        bool alreadyInLayout = string.Equals(source, layoutBase, StringComparison.OrdinalIgnoreCase);

        VolumeFacts volume = _systemInfo.GetVolumeFacts(letter);
        if (!volume.Exists || !string.Equals(volume.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase))
        {
            return Failed(result, Fail("host_volume", $"{letter} is not an NTFS volume ({volume.FileSystem ?? "unreadable"})"));
        }

        IReadOnlyDictionary<string, string>? bitlocker = await _systemInfo.GetBitLockerAsync([letter], cancellationToken).ConfigureAwait(false);
        string lockState = bitlocker is not null && bitlocker.TryGetValue(letter, out string? value) ? value : "unknown";
        if (lockState == "on")
        {
            return Failed(result, Fail("host_volume", $"BitLocker is on for {letter}: a VHDX boot volume cannot be BitLocker protected. Turn it off and decrypt first."));
        }

        if (!_host.FileExists(source))
        {
            return Failed(result, Fail("base", $"{source} does not exist"));
        }

        VhdxFileFact baseFact = _host.GetFileFact(source)!;
        bool crossVolume = !string.Equals(Path.GetPathRoot(source), Path.GetPathRoot(layoutBase), StringComparison.OrdinalIgnoreCase);
        long needMb = _options.CriticalFreeMb + (crossVolume ? baseFact.Length / (1024 * 1024) : 0);
        long freeMb = (volume.FreeBytes ?? 0) / (1024 * 1024);
        if (freeMb < needMb)
        {
            return Failed(result, Fail("host_volume", $"{letter} has {freeMb} MB free; at least {needMb} MB are needed (critical level{(crossVolume ? " plus the base file" : string.Empty)})"));
        }

        if (!alreadyInLayout && _host.FileExists(layoutBase))
        {
            return Failed(result, Fail("base", $"{layoutBase} already exists; re-run with --base {layoutBase}"));
        }

        if (_provisionHost.IsFileInUse(source))
        {
            return Failed(result, Fail("base", "the base VHDX is in use (attached, booted or open in a process)"));
        }

        VirtualDiskStatus attach = _virtualDisks.Query(source);
        if (attach.IsAttached)
        {
            return Failed(result, Fail("base", "the base VHDX is attached; detach it first (it must not be mounted or booted)"));
        }

        VirtualDiskIdentifiers ident = _disks.GetIdentifiers(source);
        if (ident.IsDifferencing == true)
        {
            return Failed(result, Fail("base", "the base is a differencing disk; the baseline must be a standalone VHDX"));
        }

        foreach (string directory in new[] { Path.GetDirectoryName(source)!, paths.HostRoot, paths.Root }.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            foreach (string other in _provisionHost.ListVhdx(directory))
            {
                if (string.Equals(other, source, StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }

                VirtualDiskParentInfo info = _disks.GetParentInfo(other);
                bool ours = alreadyInLayout && other.StartsWith(paths.Root + @"\", StringComparison.OrdinalIgnoreCase);
                if (!ours && info.ParentPaths.Any(p => string.Equals(p, source, StringComparison.OrdinalIgnoreCase)))
                {
                    return Failed(result, Fail("base", $"{other} is a differencing child of this base; moving the base would break it"));
                }
            }
        }

        string? guidRoot = await _provisionHost.GetVolumeGuidPathAsync(letter, cancellationToken).ConfigureAwait(false);
        if (guidRoot is null)
        {
            return Failed(result, Fail("host_volume", $"the volume GUID path of {letter} could not be read (the state junctions need it)"));
        }

        result.Steps.Add(new ProvisionStep("preconditions", "done",
            $"{letter} NTFS, {freeMb} MB free, BitLocker {lockState}, base {baseFact.Length / (1024 * 1024)} MB, detached and not in use, no children elsewhere"));

        // ---- state: what is already there ----
        string? recordText = _host.ReadAllBytes(RecordPath(paths)) is { } bytes ? System.Text.Encoding.UTF8.GetString(bytes) : null;
        ProvisionRecord record = recordText is null ? new ProvisionRecord() : JsonSerializer.Deserialize<ProvisionRecord>(recordText) ?? new ProvisionRecord();
        record.HostVolume = letter;
        VhdxControlStore controlStore = new(_host, paths);
        VhdxControlLoad control = controlStore.Load();
        if (control.Status == VhdxControlStatus.Corrupt)
        {
            return Failed(result, Fail("control", "control is corrupt; nothing is changed: " + string.Join("; ", control.Problems)));
        }

        string childA = paths.Child('a');
        bool childPending = false;

        // ---- 2. move the base into the layout ----
        if (alreadyInLayout)
        {
            result.Steps.Add(new ProvisionStep("move_base", "done", $"the base is already {layoutBase}"));
        }
        else if (dry)
        {
            result.Steps.Add(new ProvisionStep("move_base", "planned", $"{source} -> {layoutBase}"));
        }
        else
        {
            _host.EnsureDirectory(paths.Root);
            _host.EnsureDirectory(paths.BaseDirectory);
            if (_host.MoveFile(source, layoutBase) is { } moveError)
            {
                return Failed(result, Fail("move_base", moveError));
            }

            record.MovedFrom = source;
            result.Steps.Add(new ProvisionStep("move_base", "performed", $"{source} -> {layoutBase}"));
        }

        // ---- the folder lock: \DMSNative is readable by SYSTEM and Administrators only (a standard user must not read or replace the baseline) ----
        if (_hostSecurity is not null)
        {
            string aclPath = letter + @"\" + VhdxPaths.RootName;
            DirectoryAclState acl = dry && !_host.FileExists(layoutBase) ? new DirectoryAclState(false, "the folder does not exist yet") : await _hostSecurity.ReadAclAsync(aclPath, cancellationToken).ConfigureAwait(false);
            if (acl.Locked == true)
            {
                result.Steps.Add(new ProvisionStep("lock_folder", "done", $"{aclPath}: {acl.Detail}"));
            }
            else if (dry)
            {
                result.Steps.Add(new ProvisionStep("lock_folder", "planned", $"{aclPath}: SYSTEM and Administrators full control, nothing for Users or Authenticated Users ({acl.Detail})"));
            }
            else if (await _hostSecurity.LockDirectoryAsync(aclPath, cancellationToken).ConfigureAwait(false) is { } lockError)
            {
                return Failed(result, Fail("lock_folder", lockError));
            }
            else
            {
                result.Steps.Add(new ProvisionStep("lock_folder", "performed", $"{aclPath}: only SYSTEM and Administrators"));
            }
        }

        // ---- 3. offline preparation (the LAST change to the baseline) ----
        if (record.OfflinePrepared || (_host.FileExists(childA) && ParentIs(childA, layoutBase)))
        {
            result.DomainPasswordChangeDisabled = record.DomainPasswordChange is not null;
            result.Steps.Add(new ProvisionStep("offline_prepare", "done", "the baseline was prepared before (ExpandOnMount, MountedDevices, state junctions) or has children; it is never opened again once children exist"));
        }
        else if (dry)
        {
            bool domainPlanned = request.DomainJoined ?? (await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false)).DomainJoined == true;
            result.DomainPasswordChangeDisabled = domainPlanned;
            result.Steps.Add(new ProvisionStep("offline_prepare", "planned",
                $"attach {layoutBase} offline; set FsDepends\\Parameters\\{VhdxOptions.ExpandOnMountValue} = 4 and set MountedDevices to C: (baseline) and D: (host volume) in its SYSTEM hive; "
                + (domainPlanned ? $"{DomainTrust.KeyBelowControlSet}\\{DomainTrust.ValueName} = 1 (domain joined: the machine account password must not change); " : string.Empty)
                + $"junction the engine and agent state into {guidRoot}DMSNative\\persist; detach"
                + (request.StageDirectory is null ? string.Empty : $"; stage {request.StageDirectory}")));
        }
        else
        {
            bool domainJoined = request.DomainJoined ?? (await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false)).DomainJoined == true;
            string? offlineError;
            try
            {
                offlineError = await PrepareOfflineAsync(layoutBase, paths, guidRoot, request.StageDirectory, record, domainJoined, cancellationToken).ConfigureAwait(false);
            }
            catch (InvalidOperationException ex)
            {
                offlineError = ex.Message;
            }

            if (offlineError is not null)
            {
                return Failed(result, Fail("offline_prepare", offlineError));
            }

            record.OfflinePrepared = true;
            WriteRecord(paths, record);
            result.DomainPasswordChangeDisabled = record.DomainPasswordChange is not null;
            result.Steps.Add(new ProvisionStep("offline_prepare", "performed", "ExpandOnMount = 4, drive letters set (baseline C:, host volume D:), "
                + (record.DomainPasswordChange is null ? string.Empty : record.DomainPasswordChange.DmsSet ? "DisablePasswordChange = 1 (domain joined: the machine account password stays as it is), " : "DisablePasswordChange was already 1 (domain joined), ")
                + "engine and agent state junctions, persist directories; detached"));
        }

        // ---- seal the identifiers (after the last modification) ----
        VhdxFileFact? fact = dry && !_host.FileExists(layoutBase) ? baseFact : _host.GetFileFact(dry && !alreadyInLayout ? source : layoutBase);
        VirtualDiskIdentifiers sealedIds = _disks.GetIdentifiers(dry && !alreadyInLayout ? source : layoutBase);
        if (record.SealedIdentifier is { } recorded && sealedIds.Identifier is { } now && !string.Equals(recorded, now.ToString(), StringComparison.OrdinalIgnoreCase))
        {
            return Failed(result, Fail("seal", $"the baseline changed since it was sealed (identifier {recorded} -> {now}); refusing to continue"));
        }

        bool sealedBefore = record.SealedIdentifier is not null;
        if (!dry && !sealedBefore && sealedIds.Identifier is { } sealedNow)
        {
            record.SealedIdentifier = sealedNow.ToString();
            WriteRecord(paths, record);
        }

        result.Steps.Add(new ProvisionStep("seal", sealedBefore ? "done" : dry ? "planned" : "performed",
            $"identifier {sealedIds.Identifier?.ToString() ?? "unreadable"}, {fact?.Length ?? 0} bytes, last write {fact?.LastWriteUtc:O}"));

        // ---- 5. child-a ----
        if (_host.FileExists(childA) && ParentIs(childA, layoutBase))
        {
            result.Steps.Add(new ProvisionStep("child_a", "done", "child-a.vhdx exists as a child of base-v1"));
        }
        else if (dry)
        {
            childPending = true;
            result.Steps.Add(new ProvisionStep("child_a", "planned", $"create {childA} as a differencing child of {layoutBase} (VirtDisk v2, diskpart fallback)"));
        }
        else
        {
            if (_host.FileExists(childA) && _host.DeleteFile(childA) is { } deleteError)
            {
                return Failed(result, Fail("child_a", $"the stale child-a.vhdx could not be deleted: {deleteError}"));
            }

            if (_disks.CreateDifferencing(childA, layoutBase) is { } createError)
            {
                return Failed(result, Fail("child_a", createError));
            }

            if (!ParentIs(childA, layoutBase))
            {
                return Failed(result, Fail("child_a", "child-a.vhdx does not read back as a child of base-v1"));
            }

            result.Steps.Add(new ProvisionStep("child_a", "performed", $"{childA} created"));
        }

        _ = childPending;

        // ---- 4. BCD entries ----
        BootStoreSnapshot snapshot;
        try
        {
            snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (BootStoreException ex)
        {
            return Failed(result, Fail("boot_entries", "the boot configuration could not be read: " + ex.Message));
        }

        string? sourceEntry = BootEntryLocator.ResolveLoaderSource(request.SourceEntry, record.SourceEntry ?? control.Value?.EntryOriginal, [record.EntryFrozen, record.EntryThaw, record.EntryTransition], snapshot, out string? sourceError);
        if (sourceEntry is null)
        {
            return Failed(result, Fail("boot_entries", sourceError!));
        }

        record.SourceEntry = sourceEntry;
        if (record.PreviousDefault is null)
        {
            record.PreviousDefault = snapshot.Manager.DefaultId;
            record.PreviousTimeout = snapshot.Manager.TimeoutSeconds;
            record.PreviousDisplayOrder = snapshot.Manager.DisplayOrder.ToList();
        }

        var wanted = new (string Role, string Description, Func<string?> Get, Action<string> Set, string File)[]
        {
            ("frozen", "DMS Native Protection (frozen)", () => record.EntryFrozen, v => record.EntryFrozen = v, "child-a.vhdx"),
            ("thaw", "DMS Native Protection (thaw)", () => record.EntryThaw, v => record.EntryThaw = v, @"base\v2.vhdx"),
            ("transition", "DMS Native Protection (transition)", () => record.EntryTransition, v => record.EntryTransition = v, "transition.vhdx"),
        };

        // Entries are the provisioning's own (the record, or adopted by description below); a control record's ids are never trusted without a match.

        foreach (var entry in wanted)
        {
            string? id = entry.Get();
            if (id is not null && snapshot.Find(id) is not null)
            {
                continue;
            }

            // A copy made by an interrupted run (the machine lost power before its id was recorded) is adopted, never duplicated.
            BootEntry? orphan = snapshot.OsLoaders.FirstOrDefault(e => e.Description == entry.Description && e.Id != sourceEntry);
            if (orphan is not null)
            {
                entry.Set(orphan.Id);
                if (!dry)
                {
                    WriteRecord(paths, record);
                }

                result.Steps.Add(new ProvisionStep($"entry_{entry.Role}", "done", $"{orphan.Id} (left by an earlier run)"));
                continue;
            }

            if (dry)
            {
                result.Steps.Add(new ProvisionStep($"entry_{entry.Role}", "planned", $"copy {sourceEntry} as \"{entry.Description}\""));
                continue;
            }

            BootCopyResult copy = await _bcd.CopyEntryAsync(sourceEntry!, entry.Description, cancellationToken).ConfigureAwait(false);
            if (!copy.Ok)
            {
                WriteRecord(paths, record);
                return Failed(result, Fail($"entry_{entry.Role}", copy.Error ?? "the entry could not be copied"));
            }

            entry.Set(copy.NewId!);
            WriteRecord(paths, record); // the id is on disk before anything points at it, so undo finds it
            result.Steps.Add(new ProvisionStep($"entry_{entry.Role}", "performed", $"{copy.NewId}"));
        }

        if (!dry)
        {
            snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
        }

        foreach (var entry in wanted)
        {
            string? id = entry.Get();
            BootEntry? loader = id is null ? null : snapshot.Find(id);
            string stepName = $"entry_{entry.Role}_device";
            if (loader is not null && loader.OsDeviceVhd is { } vhd && string.Equals(vhd.Path, VhdxPaths.BcdPath(entry.File), StringComparison.OrdinalIgnoreCase))
            {
                result.Steps.Add(new ProvisionStep(stepName, "done", $"{entry.File}"));
            }
            else if (dry)
            {
                result.Steps.Add(new ProvisionStep(stepName, "planned", $"device/osdevice = vhd=[{letter}]{VhdxPaths.BcdPath(entry.File)}"));
            }
            else if (id is not null && await _bcd.SetVhdDeviceAsync(id, new VhdReference(letter, VhdxPaths.BcdPath(entry.File)), cancellationToken).ConfigureAwait(false) is { } deviceError)
            {
                return Failed(result, Fail(stepName, deviceError));
            }
            else
            {
                result.Steps.Add(new ProvisionStep(stepName, "performed", $"vhd=[{letter}]{VhdxPaths.BcdPath(entry.File)}"));
            }
        }

        // ---- 6. control: the provisioning OWNS it. It never accepts a record that does not match its own entry ids and base. ----
        VhdxControl? existing = control.Status == VhdxControlStatus.Ok ? control.Value : null;
        bool matches = existing is not null && existing.Mode == "frozen" && existing.Phase == VhdxPhase.Idle && existing.CurrentVersion == 1 && existing.ThawVersion is null
            && existing.Versions.Count == 1 && existing.Versions[0].File == Path.GetFileName(layoutBase)
            && string.Equals(existing.Versions[0].Identifier, sealedIds.Identifier?.ToString(), StringComparison.OrdinalIgnoreCase)
            && BcdIds.Equal(existing.EntryFrozen, record.EntryFrozen) && BcdIds.Equal(existing.EntryThaw, record.EntryThaw) && BcdIds.Equal(existing.EntryTransition, record.EntryTransition);
        if (existing is not null && !matches && (existing.Versions.Count > 1 || existing.CurrentVersion != 1))
        {
            return Failed(result, Fail("control", $"the existing control record has history (version {existing.CurrentVersion} of {existing.Versions.Count}); provisioning would destroy it. Run --undo first if this layout is to be rebuilt."));
        }

        if (matches)
        {
            result.Steps.Add(new ProvisionStep("control", "done", $"version {existing!.CurrentVersion}, mode {existing.Mode}"));
        }
        else if (dry)
        {
            result.Steps.Add(new ProvisionStep("control", "planned", (existing is null ? string.Empty : "an existing control record that does not match is saved as control.prev.json and replaced: ") + "version 1, mode frozen, phase idle, the three entry ids, frozen child a"));
        }
        else
        {
            if (existing is not null)
            {
                _host.WriteAllBytes(Path.Combine(paths.Root, "control.prev.json"), JsonSerializer.SerializeToUtf8Bytes(existing, Json));
            }

            var fresh = new VhdxControl
            {
                Mode = "frozen",
                Phase = VhdxPhase.Idle,
                CurrentVersion = 1,
                FrozenChild = "a",
                ChildAPreparedAt = _clock.UtcNow,
                KeepVersions = Math.Clamp(request.KeepVersions, 1, 5),
                EntryFrozen = record.EntryFrozen,
                EntryThaw = record.EntryThaw,
                EntryTransition = record.EntryTransition,
                EntryOriginal = sourceEntry,
                UpdatedAt = _clock.UtcNow,
            };
            fresh.Versions.Add(new VhdxVersion
            {
                N = 1,
                File = Path.GetFileName(layoutBase),
                CreatedAt = _clock.UtcNow,
                Identifier = sealedIds.Identifier?.ToString(),
                Length = fact?.Length,
                LastWrite = fact?.LastWriteUtc,
            });
            if (controlStore.Write(fresh) is { } writeError)
            {
                return Failed(result, Fail("control", writeError));
            }

            result.Steps.Add(new ProvisionStep("control", "performed", existing is null ? "version 1, mode frozen" : "replaced (the previous record is control.prev.json): version 1, mode frozen"));
        }

        // ---- 7. the default and the menu ----
        bool defaultOk = record.EntryFrozen is not null && BcdIds.Equal(snapshot.Manager.DefaultId, record.EntryFrozen);
        if (defaultOk)
        {
            result.Steps.Add(new ProvisionStep("default_entry", "done", "the frozen entry is the default"));
        }
        else if (dry)
        {
            result.Steps.Add(new ProvisionStep("default_entry", "planned", $"default = the frozen entry (previous default {record.PreviousDefault ?? "none"} is remembered for --undo)"));
        }
        else
        {
            WriteRecord(paths, record);
            // default and display order in one operation (the default is never outside the order)
            if (await BootDefaultOrder.SetAsync(_bcd, snapshot.Manager, record.EntryFrozen!, [record.EntryFrozen!], cancellationToken).ConfigureAwait(false) is { } defaultError)
            {
                return Failed(result, Fail("default_entry", defaultError));
            }

            result.Steps.Add(new ProvisionStep("default_entry", "performed", "the frozen entry is the default"));
        }

        // No boot menu for students: only the entry that boots next is displayed, and the menu does not wait. The service OS entry (and the other DMS entries) stay in the
        // store: dmsfreeze vhdx boot-once service-os boots it once through a boot sequence.
        bool orderOk = record.EntryFrozen is not null && snapshot.Manager.DisplayOrder.Count == 1 && BcdIds.Equal(snapshot.Manager.DisplayOrder[0], record.EntryFrozen);
        if (orderOk)
        {
            result.Steps.Add(new ProvisionStep("menu_order", "done", "the menu shows only the frozen entry"));
        }
        else if (dry)
        {
            result.Steps.Add(new ProvisionStep("menu_order", "planned", $"displayorder = [the frozen entry] only (now {snapshot.Manager.DisplayOrder.Count} entr{(snapshot.Manager.DisplayOrder.Count == 1 ? "y" : "ies")}; remembered for --undo)"));
        }
        else if (await _bcd.SetDisplayOrderAsync([record.EntryFrozen!], cancellationToken).ConfigureAwait(false) is { } orderError)
        {
            return Failed(result, Fail("menu_order", orderError));
        }
        else
        {
            result.Steps.Add(new ProvisionStep("menu_order", "performed", "the menu shows only the frozen entry"));
        }

        if (snapshot.Manager.TimeoutSeconds == MenuTimeoutSeconds)
        {
            result.Steps.Add(new ProvisionStep("menu_timeout", "done", "0 s: no boot menu"));
        }
        else if (dry)
        {
            result.Steps.Add(new ProvisionStep("menu_timeout", "planned", $"0 s (now {snapshot.Manager.TimeoutSeconds?.ToString() ?? "unset"})"));
        }
        else if (await _bcd.SetTimeoutAsync(MenuTimeoutSeconds, cancellationToken).ConfigureAwait(false) is { } timeoutError)
        {
            return Failed(result, Fail("menu_timeout", timeoutError));
        }
        else
        {
            result.Steps.Add(new ProvisionStep("menu_timeout", "performed", "0 s: no boot menu"));
        }

        bool serviceInStore = snapshot.Find(sourceEntry!) is not null;
        result.Steps.Add(new ProvisionStep("service_os_entry", serviceInStore ? "done" : "failed",
            serviceInStore ? $"{sourceEntry} stays in the boot configuration (not displayed); boot it once with: dmsfreeze vhdx boot-once service-os"
                : "the service OS entry is not in the boot configuration; there is no recovery entry"));

        if (!dry)
        {
            WriteRecord(paths, record);
        }

        return result;
    }

    private static ProvisionResult Failed(ProvisionResult result, string error) =>
        new ProvisionResult { DryRun = result.DryRun, Error = error, DomainPasswordChangeDisabled = result.DomainPasswordChangeDisabled }.WithSteps(result.Steps);

    private bool ParentIs(string child, string parent)
    {
        VirtualDiskParentInfo info = _disks.GetParentInfo(child);
        if (info.IsDifferencing is null)
        {
            return _host.FileExists(child); // unreadable (diskpart only): existence is all that can be checked
        }

        return info.IsDifferencing == true && info.ParentPaths.Any(p => string.Equals(p, parent, StringComparison.OrdinalIgnoreCase));
    }

    private static string? NormalizeLetter(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        string text = value.Trim().TrimEnd('\\');
        if (text.Length == 1 && char.IsLetter(text[0]))
        {
            text += ":";
        }

        return text.Length == 2 && char.IsLetter(text[0]) && text[1] == ':' ? text.ToUpperInvariant() : null;
    }

    private void WriteRecord(VhdxPaths paths, ProvisionRecord record)
    {
        _host.EnsureDirectory(paths.Root);
        byte[] bytes = System.Text.Encoding.UTF8.GetBytes(JsonSerializer.Serialize(record, Json));
        if (_host.ReadAllBytes(RecordPath(paths)) is { } existing && existing.AsSpan().SequenceEqual(bytes))
        {
            return; // unchanged: a repeated run writes nothing
        }

        _host.WriteAllBytes(RecordPath(paths), bytes);
    }

    /// <summary>Attach offline, set ExpandOnMount and the drive letters (MountedDevices) in the SYSTEM hive, make the state junctions, stage files, detach. Always detaches.</summary>
    private async Task<string?> PrepareOfflineAsync(string layoutBase, VhdxPaths paths, string guidRoot, string? stage, ProvisionRecord record, bool domainJoined, CancellationToken cancellationToken)
    {
        OfflineSession session = await _offline.OpenAsync(layoutBase, cancellationToken).ConfigureAwait(false);
        string? error = null;
        try
        {
            if (!session.Ok)
            {
                error = session.Error ?? "the baseline could not be attached offline";
                return error;
            }

            error = await _offline.SetSystemDwordAsync(session, @"Services\FsDepends\Parameters", VhdxOptions.ExpandOnMountValue, VhdxOptions.ExpandOnMountRequired, cancellationToken).ConfigureAwait(false);
            if (error is not null)
            {
                return error;
            }

            // The baseline is only ever opened here (never again once children exist), so the source PC's drive letter mapping is replaced exactly once.
            error = await _offline.SetMountedDevicesAsync(session, guidRoot, cancellationToken).ConfigureAwait(false);
            if (error is not null)
            {
                error = "the drive letters (MountedDevices) could not be set in the baseline: " + error;
                return error;
            }

            error = await _offline.HideHostDriveAsync(session, cancellationToken).ConfigureAwait(false);
            if (error is not null)
            {
                error = "the host drive could not be hidden from users in the baseline: " + error;
                return error;
            }

            // A domain-joined PC that returns to its baseline at every restart forgets the machine account password Windows changes every 30 days.
            if (domainJoined || record.DomainPasswordChange is not null)
            {
                error = await DisableDomainPasswordChangeAsync(session, paths, record, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    error = "the machine account password change could not be disabled in the baseline: " + error;
                    return error;
                }
            }

            string persistRoot = Path.Combine(guidRoot, VhdxPaths.RootName, "persist");
            var links = new VhdxStateLinks(_directories,
                Path.Combine(session.WindowsRoot!, _engineRootInImage), Path.Combine(session.WindowsRoot!, _agentStateInImage));
            IReadOnlyList<string> problems = await links.EnsureAsync(persistRoot, cancellationToken).ConfigureAwait(false);
            if (problems.Count > 0)
            {
                error = "the state junctions could not be created inside the baseline: " + string.Join("; ", problems);
                return error;
            }

            if (stage is not null)
            {
                _directories.SyncTree(stage, Path.Combine(session.WindowsRoot!, "ProgramData", "DMS", "Setup"));
            }

            return null;
        }
        finally
        {
            string? closed = await _offline.CloseAsync(session, layoutBase, cancellationToken).ConfigureAwait(false);
            if (closed is not null && error is null)
            {
                // The preparation worked but the baseline is still attached: the caller must see that, nothing can continue with an open baseline.
                throw new InvalidOperationException("the baseline could not be detached after the preparation: " + closed);
            }
        }
    }

    /// <summary>
    /// Sets <c>DisablePasswordChange = 1</c> in the open baseline. The previous value goes into the record BEFORE it is written (a re-run after an interruption must
    /// not take DMS's own 1 for the original), and nothing is recorded as DMS's when the baseline already had the 1.
    /// </summary>
    private async Task<string?> DisableDomainPasswordChangeAsync(OfflineSession session, VhdxPaths paths, ProvisionRecord record, CancellationToken cancellationToken)
    {
        if (record.DomainPasswordChange is null)
        {
            (int? current, string? readError) = await _offline.ReadSystemDwordAsync(session, DomainTrust.KeyBelowControlSet, DomainTrust.ValueName, cancellationToken).ConfigureAwait(false);
            if (readError is not null)
            {
                return readError;
            }

            record.DomainPasswordChange = new DomainPasswordChangeRecord { Previous = current, DmsSet = current != 1 };
            WriteRecord(paths, record);
        }

        return record.DomainPasswordChange.DmsSet
            ? await _offline.SetSystemDwordAsync(session, DomainTrust.KeyBelowControlSet, DomainTrust.ValueName, 1, cancellationToken).ConfigureAwait(false)
            : null;
    }

    /// <summary>
    /// Undo of <see cref="DisableDomainPasswordChangeAsync"/>: only when DMS set it and the value is still 1, back to what it was (or removed). The disposable children are
    /// about to be deleted, so changing the baseline now breaks nothing. A failure is a warning: it must never stop the uninstall.
    /// </summary>
    private async Task RestoreDomainPasswordChangeAsync(VhdxPaths paths, DomainPasswordChangeRecord change, ProvisionResult result, CancellationToken cancellationToken)
    {
        string baseFile = Path.Combine(paths.BaseDirectory, VhdxPaths.VersionFileName(1));
        void Note(string status, string detail) => result.Steps.Add(new ProvisionStep("domain_password_change", status, detail));
        if (!_host.FileExists(baseFile))
        {
            Note("skipped", "the baseline is gone; nothing to restore");
            return;
        }

        if (_provisionHost.IsFileInUse(baseFile) || _virtualDisks.Query(baseFile).IsAttached)
        {
            Note("warning", $"the baseline is in use, so DisablePasswordChange was left at 1 in {baseFile}");
            return;
        }

        OfflineSession session = await _offline.OpenAsync(baseFile, cancellationToken).ConfigureAwait(false);
        string? error = null;
        string detail = string.Empty;
        try
        {
            if (!session.Ok)
            {
                error = session.Error ?? "the baseline could not be attached offline";
            }
            else
            {
                (int? current, string? readError) = await _offline.ReadSystemDwordAsync(session, DomainTrust.KeyBelowControlSet, DomainTrust.ValueName, cancellationToken).ConfigureAwait(false);
                if (readError is not null)
                {
                    error = readError;
                }
                else if (current != 1)
                {
                    detail = "the value is no longer the one DMS set; left as it is";
                }
                else if (change.Previous is { } previous)
                {
                    error = await _offline.SetSystemDwordAsync(session, DomainTrust.KeyBelowControlSet, DomainTrust.ValueName, previous, cancellationToken).ConfigureAwait(false);
                    detail = $"DisablePasswordChange back to {previous}";
                }
                else
                {
                    error = await _offline.DeleteSystemValueAsync(session, DomainTrust.KeyBelowControlSet, DomainTrust.ValueName, cancellationToken).ConfigureAwait(false);
                    detail = "DisablePasswordChange removed again";
                }
            }
        }
        finally
        {
            string? closed = await _offline.CloseAsync(session, baseFile, CancellationToken.None).ConfigureAwait(false);
            if (closed is not null && error is null)
            {
                error = "the baseline could not be detached afterwards: " + closed;
            }
        }

        if (error is null)
        {
            Note("performed", detail);
        }
        else
        {
            Note("warning", $"DisablePasswordChange could not be restored in {baseFile} (left as it is): {error}");
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // undo
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Restores the previous BCD default and menu timeout, removes the three DMS entries and the disposable files (children, control, record). The base files and
    /// the persist folder are never touched.
    /// </summary>
    public async Task<ProvisionResult> UndoAsync(string hostVolume, bool dryRun, CancellationToken cancellationToken)
    {
        var result = new ProvisionResult { DryRun = dryRun };
        string? letter = NormalizeLetter(hostVolume);
        if (letter is null)
        {
            result.Steps.Add(new ProvisionStep("undo", "failed", "--host-volume <letter> is needed"));
            return Failed(result, "--host-volume <letter> is needed");
        }

        var paths = new VhdxPaths(letter + @"\");
        if (!dryRun && !_systemInfo.IsProcessElevated())
        {
            return Failed(result, "this command needs an elevated prompt");
        }

        if (_host.ReadAllBytes(RecordPath(paths)) is not { } bytes)
        {
            result.Steps.Add(new ProvisionStep("undo", "skipped", "no provisioning record: nothing was provisioned by this tool on " + letter));
            return result;
        }

        ProvisionRecord record = JsonSerializer.Deserialize<ProvisionRecord>(System.Text.Encoding.UTF8.GetString(bytes)) ?? new ProvisionRecord();
        int? thawVersion = new VhdxControlStore(_host, paths).Load().Value?.ThawVersion;
        string[] disposable = thawVersion is { } tv
            ? [paths.Child('a'), paths.Child('b'), paths.Transition, paths.ThawFile(tv)]
            : [paths.Child('a'), paths.Child('b'), paths.Transition];
        if (disposable.Any(f => _host.FileExists(f) && _provisionHost.IsFileInUse(f)))
        {
            return Failed(result, "a DMS child disk is in use (booted or attached); undo from the service OS, not from the protected session");
        }

        BootStoreSnapshot snapshot;
        try
        {
            snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (BootStoreException ex)
        {
            return Failed(result, "the boot configuration could not be read: " + ex.Message);
        }

        string?[] ours = [record.EntryFrozen, record.EntryThaw, record.EntryTransition];
        bool defaultIsOurs = snapshot.Manager.DefaultId is { } def && ours.Any(id => BcdIds.Equal(id, def));
        string? restoreTo = record.PreviousDefault is { } previous && snapshot.Find(previous) is not null ? previous : record.SourceEntry;
        if (defaultIsOurs && restoreTo is not null && snapshot.Find(restoreTo) is not null)
        {
            if (dryRun)
            {
                result.Steps.Add(new ProvisionStep("default_entry", "planned", $"default = {restoreTo}"));
            }
            else if (await BootDefaultOrder.SetAsync(_bcd, snapshot.Manager, restoreTo, [restoreTo], cancellationToken).ConfigureAwait(false) is { } error)
            {
                return Failed(result, error);
            }
            else
            {
                result.Steps.Add(new ProvisionStep("default_entry", "performed", $"default = {restoreTo}"));
            }
        }
        else if (defaultIsOurs)
        {
            return Failed(result, "the previous default entry no longer exists and no service OS entry is recorded; set the default with bcdedit first");
        }
        else
        {
            result.Steps.Add(new ProvisionStep("default_entry", "done", "the default is not a DMS entry"));
        }

        if (record.PreviousTimeout is { } timeout && snapshot.Manager.TimeoutSeconds != timeout)
        {
            if (dryRun)
            {
                result.Steps.Add(new ProvisionStep("menu_timeout", "planned", $"{timeout} s"));
            }
            else if (await _bcd.SetTimeoutAsync(timeout, cancellationToken).ConfigureAwait(false) is { } error)
            {
                return Failed(result, error);
            }
            else
            {
                result.Steps.Add(new ProvisionStep("menu_timeout", "performed", $"{timeout} s"));
            }
        }

        if (record.PreviousDisplayOrder is { Count: > 0 } previousOrder)
        {
            string[] restore = previousOrder.Where(id => snapshot.Find(id) is not null && !ours.Any(o => BcdIds.Equal(o, id))).ToArray();
            string? defaultAfter = defaultIsOurs ? restoreTo : snapshot.Manager.DefaultId;
            if (defaultAfter is not null && restore.Length > 0 && !restore.Any(id => BcdIds.Equal(id, defaultAfter)))
            {
                restore = [defaultAfter, .. restore]; // the default stays in the order: the boot manager would boot the first entry otherwise
            }

            bool same = snapshot.Manager.DisplayOrder.Count == restore.Length && snapshot.Manager.DisplayOrder.Zip(restore).All(p => BcdIds.Equal(p.First, p.Second));
            if (restore.Length == 0 || same)
            {
                result.Steps.Add(new ProvisionStep("menu_order", "done", "the boot menu order is already what it was"));
            }
            else if (dryRun)
            {
                result.Steps.Add(new ProvisionStep("menu_order", "planned", $"displayorder = {string.Join(", ", restore)}"));
            }
            else if (await _bcd.SetDisplayOrderAsync(restore, cancellationToken).ConfigureAwait(false) is { } orderError)
            {
                return Failed(result, orderError);
            }
            else
            {
                result.Steps.Add(new ProvisionStep("menu_order", "performed", $"displayorder = {string.Join(", ", restore)}"));
            }
        }

        foreach (string? id in ours.Where(id => id is not null))
        {
            if (snapshot.Find(id!) is null)
            {
                result.Steps.Add(new ProvisionStep("remove_entry", "done", $"{id} is already gone"));
            }
            else if (dryRun)
            {
                result.Steps.Add(new ProvisionStep("remove_entry", "planned", id!));
            }
            else if (await _bcd.DeleteEntryAsync(id!, cancellationToken).ConfigureAwait(false) is { } error)
            {
                return Failed(result, error);
            }
            else
            {
                result.Steps.Add(new ProvisionStep("remove_entry", "performed", id!));
            }
        }

        if (record.DomainPasswordChange is { DmsSet: true } domainChange)
        {
            if (dryRun)
            {
                result.Steps.Add(new ProvisionStep("domain_password_change", "planned", $"DisablePasswordChange {(domainChange.Previous is { } was ? "back to " + was : "removed")} in the baseline (DMS set it)"));
            }
            else
            {
                await RestoreDomainPasswordChangeAsync(paths, domainChange, result, cancellationToken).ConfigureAwait(false);
            }
        }

        // The installer's record goes too: left behind with phase "done" it blocked every reinstall after an uninstall (E-lab-5, CIU).
        string[] files = [.. disposable, paths.ControlSlot("a"), paths.ControlSlot("b"), Path.Combine(paths.Root, "control.prev.json"), RecordPath(paths),
            Path.Combine(paths.Root, Install.InstallStateStore.FileName)];
        foreach (string file in files.Where(f => _host.FileExists(f)))
        {
            if (dryRun)
            {
                result.Steps.Add(new ProvisionStep("remove_file", "planned", file));
            }
            else if (_host.DeleteFile(file) is { } error)
            {
                return Failed(result, error);
            }
            else
            {
                result.Steps.Add(new ProvisionStep("remove_file", "performed", file));
            }
        }

        result.Steps.Add(new ProvisionStep("base_files", "skipped", "the baseline versions and \\DMSNative\\persist are never deleted by undo"
            + (record.MovedFrom is null ? string.Empty : $"; the base was moved from {record.MovedFrom} and stays in the layout")));
        return result;
    }

    /// <summary>Boots recovery once: <c>service-os</c> sets the boot sequence to the remembered original loader entry (the menu is hidden, the entry is still in the store).</summary>
    public Task<ProviderOpResult> BootOnceAsync(string target, CancellationToken cancellationToken) =>
        _status is null
            ? Task.FromResult(ProviderOpResult.Fail(ErrorCodes.InternalError, "no provider manager is wired"))
            : _status.BootOnceAsync(target, cancellationToken);

    // ------------------------------------------------------------------------------------------------------------------------
    // status
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>Read only diagnostics: what the provider itself reports, plus the files and the provisioning record.</summary>
    public async Task<VhdxStatus> StatusAsync(CancellationToken cancellationToken)
    {
        var status = new VhdxStatus();
        if (_status is null)
        {
            status.Notes.Add("no provider manager is wired");
            return status;
        }

        VhdxObservation obs = await _status.ObserveAsync(cancellationToken).ConfigureAwait(false);
        status.HostRoot = obs.Facts.HostRoot;
        status.HostLetter = obs.Facts.HostLetter;
        status.Running = VhdxPaths.Wire(obs.Slot);
        status.RunningLocation = obs.Facts.RunningDiskLocation;
        if (obs.Paths is null)
        {
            status.Notes.Add(obs.Facts.Readable ? "no DMSNative folder was found on any NTFS volume: not provisioned" : "the host facts could not be read: " + obs.Facts.Error);
            return status;
        }

        status.ControlStatus = obs.Control?.Status.ToString().ToLowerInvariant();
        status.Control = obs.Value;
        status.BcdError = obs.BcdError;
        if (obs.Bcd is { } bcd)
        {
            status.Default = bcd.Manager.DefaultId;
            status.Timeout = bcd.Manager.TimeoutSeconds;
            status.CurrentEntry = bcd.CurrentId;
            foreach (BootEntry e in bcd.OsLoaders)
            {
                status.Entries.Add($"{e.Id}  {e.Description}  osdevice={e.OsDevice}");
            }
        }

        foreach (string file in new[] { obs.Paths.Child('a'), obs.Paths.Child('b'), obs.Paths.ThawFile(obs.Value?.ThawVersion ?? (obs.Value?.Versions.Count > 0 ? obs.Value.Versions.Max(v => v.N) + 1 : 2)), obs.Paths.Transition }.Concat(obs.Value?.Versions.Select(v => obs.Paths.Version(v)) ?? []))
        {
            VhdxFileFact? fact = _host.GetFileFact(file);
            VirtualDiskParentInfo info = fact is null ? VirtualDiskParentInfo.Unknown("missing") : _disks.GetParentInfo(file);
            status.Files.Add(new VhdxFileStatus(file, fact is not null, fact?.Length, info.ParentPaths.FirstOrDefault()));
        }

        if (_host.ReadAllBytes(RecordPath(obs.Paths)) is { } recordBytes)
        {
            status.Record = JsonSerializer.Deserialize<ProvisionRecord>(System.Text.Encoding.UTF8.GetString(recordBytes));
        }

        status.Readiness.AddRange(await _status.EvaluateReadinessAsync(obs, cancellationToken).ConfigureAwait(false));
        VhdxFindings findings = _status.Analyse(obs);
        status.Findings.AddRange(findings.BcdMismatches.Select(m => "bcd: " + m));
        status.Findings.AddRange(findings.IntegrityFailures.Select(m => "integrity: " + m));
        return status;
    }
}

public sealed record VhdxFileStatus(string Path, bool Exists, long? Length, string? Parent);

/// <summary>The result of <c>dmsfreeze vhdx status</c>.</summary>
public sealed class VhdxStatus
{
    public string? HostRoot { get; set; }

    public string? HostLetter { get; set; }

    public string? Running { get; set; }

    public string? RunningLocation { get; set; }

    public string? ControlStatus { get; set; }

    public VhdxControl? Control { get; set; }

    public string? BcdError { get; set; }

    public string? Default { get; set; }

    public int? Timeout { get; set; }

    public string? CurrentEntry { get; set; }

    public List<string> Entries { get; } = new();

    public List<VhdxFileStatus> Files { get; } = new();

    public ProvisionRecord? Record { get; set; }

    public List<BootReadinessCheck> Readiness { get; } = new();

    public List<string> Findings { get; } = new();

    public List<string> Notes { get; } = new();
}

internal static class ProvisionResultExtensions
{
    public static ProvisionResult WithSteps(this ProvisionResult result, IEnumerable<ProvisionStep> steps)
    {
        result.Steps.AddRange(steps);
        return result;
    }
}
