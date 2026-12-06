using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Providers.Recovery;

/// <summary>
/// Folder layout of the re-image recovery provider on the host volume (EXPERIMENTAL, lab only: see docs/native-protection/RECOVERY_PROVIDER_DESIGN.md).
/// <code>
/// \DMSRecovery\
///     winpe\boot.wim, boot.sdi, winpe-manifest.json     the customer-built WinPE (DMS never ships it) and its recorded hash
///     images\baseline-&lt;id&gt;.wim, baseline-&lt;id&gt;.json    baseline images and their manifests (hash, index, size)
///     pending-op.json                                   the request the WinPE runner executes (written by the engine)
///     result.json                                       what the WinPE runner did (written by the runner)
/// </code>
/// </summary>
public sealed class RecoveryPaths
{
    public const string RootName = "DMSRecovery";

    /// <summary>The description of the one-time WinPE ramdisk boot entry (how the provider finds its own entry again).</summary>
    public const string EntryDescription = "DMS Recovery (WinPE)";

    public RecoveryPaths(string hostVolume)
    {
        HostVolume = NormalizeVolume(hostVolume);
        Root = HostVolume + @"\" + RootName;
        WinPeDirectory = Root + @"\winpe";
        WinPeWim = WinPeDirectory + @"\boot.wim";
        BootSdi = WinPeDirectory + @"\boot.sdi";
        WinPeManifest = WinPeDirectory + @"\winpe-manifest.json";
        ImagesDirectory = Root + @"\images";
        PendingOp = Root + @"\pending-op.json";
        Result = Root + @"\result.json";
        RunnerDirectory = Root + @"\runner";
        RunnerScript = RunnerDirectory + @"\dms-recovery-runner.ps1";
        StageDirectory = Root + @"\stage";
        LogsDirectory = Root + @"\logs";
    }

    /// <summary>The runner the WinPE loader executes (staged by the engine at every request, so a runner fix ships with an engine release instead of a WinPE rebuild).</summary>
    public string RunnerDirectory { get; }

    public string RunnerScript { get; }

    /// <summary>Per-request personalization (unattend, first-boot bootstrap, drivers), rebuilt for every request.</summary>
    public string StageDirectory { get; }

    /// <summary>Logs the runner copies here (DISM, robocopy, bcdboot), kept across the purge.</summary>
    public string LogsDirectory { get; }

    /// <summary>The volume with its colon, upper case (<c>C:</c>).</summary>
    public string HostVolume { get; }

    public string Root { get; }

    public string WinPeDirectory { get; }

    public string WinPeWim { get; }

    public string BootSdi { get; }

    public string WinPeManifest { get; }

    public string ImagesDirectory { get; }

    public string PendingOp { get; }

    public string Result { get; }

    public string ImagePath(string id) => ImagesDirectory + @"\baseline-" + id + ".wim";

    public string ImageManifestPath(string id) => ImagesDirectory + @"\baseline-" + id + ".json";

    /// <summary>The BCD form of a path inside the layout (<c>\DMSRecovery\winpe\boot.wim</c>); the drive letter is applied by the caller.</summary>
    public static string BcdPath(string relativeUnderRoot) => @"\" + RootName + @"\" + relativeUnderRoot.TrimStart('\\');

    public static string NormalizeVolume(string volume)
    {
        string v = volume.Trim().TrimEnd('\\').ToUpperInvariant();
        return v.Length == 1 ? v + ":" : v;
    }

    /// <summary>A baseline id is a short token that becomes part of a file name: letters, digits, dash, underscore.</summary>
    public static bool IsValidId(string? id) =>
        !string.IsNullOrEmpty(id) && id.Length <= 40 && id.All(c => char.IsAsciiLetterOrDigit(c) || c is '-' or '_');
}

/// <summary>Result of one preflight check. <see cref="Status"/> is <c>pass</c>, <c>warn</c>, <c>fail</c> or <c>unknown</c>; a <c>fail</c> blocks the operation the check belongs to.</summary>
public sealed record RecoveryCheck(string Id, string Status, string Detail)
{
    public bool Blocking => Status == "fail";

    public static RecoveryCheck Pass(string id, string detail) => new(id, "pass", detail);

    public static RecoveryCheck Warn(string id, string detail) => new(id, "warn", detail);

    public static RecoveryCheck Fail(string id, string detail) => new(id, "fail", detail);

    public static RecoveryCheck Unknown(string id, string detail) => new(id, "unknown", detail);
}

/// <summary>Everything the preflight read. <see cref="CanReimage"/> / <see cref="CanCapture"/> / <see cref="CanBuildWinPe"/> are false when a check that belongs to that operation failed.</summary>
public sealed class RecoveryPreflight
{
    public required IReadOnlyList<RecoveryCheck> Checks { get; init; }

    public bool CanBuildWinPe { get; init; }

    public bool CanCapture { get; init; }

    public bool CanReimage { get; init; }

    public bool? WinPePresent { get; init; }

    public bool? WinPeHashOk { get; init; }

    public bool? BaselinePresent { get; init; }

    public bool? BaselineHashOk { get; init; }

    /// <summary>BitLocker protection of the host volume: <c>on</c>, <c>off</c> or <c>unknown</c>.</summary>
    public string BitLocker { get; init; } = "unknown";

    public long? HostFreeMb { get; init; }

    public string? AdkRoot { get; init; }

    public string? DefaultBaselineId { get; init; }
}

// ---- files on disk (snake_case through FreezeJson) -------------------------------------------------------------------------------------

/// <summary>The manifest next to a baseline image. The hash is what the engine and the WinPE runner verify before the image is applied.</summary>
public sealed record BaselineManifest
{
    public string Id { get; init; } = string.Empty;

    /// <summary><c>wim</c> (DISM /Apply-Image; implemented) or <c>ffu</c> (planned, not implemented).</summary>
    public string Kind { get; init; } = "wim";

    public string File { get; init; } = string.Empty;

    public string Sha256 { get; init; } = string.Empty;

    public long SizeBytes { get; init; }

    public int ImageIndex { get; init; } = 1;

    public string? ImageName { get; init; }

    public DateTimeOffset CreatedAt { get; init; }

    public string? SourceVolume { get; init; }

    public string? OsBuild { get; init; }

    public string? CapturedBy { get; init; }

    public string? EngineVersion { get; init; }

    /// <summary>True for a sysprep-generalized golden image imported from the server (it may be put on this PC with a personalization).</summary>
    public bool Generalized { get; init; }

    /// <summary><c>capture</c> (made on this PC) or <c>import</c> (downloaded from the DMS image library).</summary>
    public string Origin { get; init; } = "capture";
}

/// <summary>The manifest of the customer-built WinPE (<c>winpe-manifest.json</c>), written by <c>recovery build-winpe</c>. The engine verifies <c>boot.wim</c> against it before every WinPE boot it requests.</summary>
public sealed record WinPeManifest
{
    public string File { get; init; } = "boot.wim";

    public string Sha256 { get; init; } = string.Empty;

    public long SizeBytes { get; init; }

    public DateTimeOffset BuiltAt { get; init; }

    public string Architecture { get; init; } = "amd64";

    public string? AdkRoot { get; init; }

    public IReadOnlyList<string> Packages { get; init; } = Array.Empty<string>();

    public string? RunnerSha256 { get; init; }

    public string? BuiltBy { get; init; }
}

/// <summary>BitLocker part of a pending operation.</summary>
public sealed record PendingBitLocker
{
    /// <summary>State of the host volume when the request was made: <c>on</c>, <c>off</c> or <c>unknown</c>.</summary>
    public string State { get; init; } = "unknown";

    /// <summary>True when the engine suspended the protectors for one reboot (<c>manage-bde -protectors -disable -RebootCount 1</c>) for this request.</summary>
    public bool Suspended { get; init; }

    /// <summary><c>suspend</c> (unattended, key is in the clear until protection resumes) or <c>recovery_key</c> (the runner asks for the key; emergency, attended).</summary>
    public string Unlock { get; init; } = "suspend";
}

/// <summary>The request the WinPE runner executes (<c>\DMSRecovery\pending-op.json</c>). Only the runner and the engine touch it; the runner deletes nothing but writes <c>result.json</c>.</summary>
public sealed record PendingOp
{
    /// <summary><c>reimage</c> or <c>boot_once</c> (WinPE shell for emergency recovery, no image is applied).</summary>
    public string Op { get; init; } = "reimage";

    public DateTimeOffset RequestedAt { get; init; }

    public string? RequestedBy { get; init; }

    /// <summary>Random token echoed in <c>result.json</c> so a stale result is never taken for the answer to this request.</summary>
    public string Nonce { get; init; } = string.Empty;

    public string Volume { get; init; } = "C:";

    /// <summary>Volume serial number of the host volume (lower case hex, no <c>0x</c>) when the request was written; the WinPE runner refuses a volume with another serial. Null from older engines (not checked then).</summary>
    public string? HostVolumeSerial { get; init; }

    public string? BaselineId { get; init; }

    public string? BaselineFile { get; init; }

    public string? BaselineSha256 { get; init; }

    public int ImageIndex { get; init; } = 1;

    public string? WinPeSha256 { get; init; }

    /// <summary><c>purge_in_place</c> (delete everything on the volume except the folders in <see cref="KeepPaths"/>, then apply) or <c>format</c> (the image is on another volume).</summary>
    public string Mode { get; init; } = "purge_in_place";

    /// <summary>Top level folders of the volume that are never deleted (the recovery folder itself, redirected-data folders).</summary>
    public IReadOnlyList<string> KeepPaths { get; init; } = Array.Empty<string>();

    public string? EntryId { get; init; }

    public PendingBitLocker BitLocker { get; init; } = new();

    /// <summary>SHA-256 of <c>\DMSRecovery\runner\dms-recovery-runner.ps1</c>; the WinPE loader runs that file only when it matches.</summary>
    public string? RunnerSha256 { get; init; }

    /// <summary>Set for a generalized image deployed to this PC (golden image): what the runner adds after applying it. For <c>capture</c>: the reference PC's own answer file and bootstrap, written after the capture.</summary>
    public PendingPersonalize? Personalize { get; init; }

    /// <summary><c>capture</c>: the id of the image file the runner writes (<c>images\capture-&lt;id&gt;.wim</c>).</summary>
    public string? CaptureId { get; init; }

    /// <summary><c>capture</c>: the image name stored in the WIM.</summary>
    public string? CaptureName { get; init; }
}

/// <summary>
/// What the runner does after applying a generalized image so the PC comes back as itself: offline drivers, the per-PC answer file
/// (name, offline domain join, local admin), the first-boot bootstrap that re-installs the DMS agent, boot files and an image marker.
/// Paths are relative to <c>\DMSRecovery\</c>.
/// </summary>
public sealed record PendingPersonalize
{
    /// <summary><c>stage\unattend.xml</c>, copied to <c>Windows\Panther\unattend.xml</c> (image-supplied answer files are removed first).</summary>
    public string? Unattend { get; init; }

    /// <summary><c>stage\bootstrap</c>: the first-boot script and the agent installer; stays in <c>\DMSRecovery</c>, the answer file starts it.</summary>
    public string? Bootstrap { get; init; }

    /// <summary><c>stage\drivers</c>: extracted driver folders added with <c>dism /Add-Driver /Recurse</c> (never <c>/ForceUnsigned</c>).</summary>
    public string? Drivers { get; init; }

    /// <summary>Rebuild the boot files on the EFI system partition from the applied Windows (<c>bcdboot ... /f UEFI</c>).</summary>
    public bool Bcdboot { get; init; } = true;

    /// <summary>Use the Windows UEFI CA 2023 boot files (<c>bcdboot /bootex</c>) because the PC's firmware revokes the 2011 ones.</summary>
    public bool BootEx { get; init; }

    /// <summary>Written to <c>HKLM\SOFTWARE\DMS\Image</c> of the applied Windows (offline), so the agent reports which image the PC runs.</summary>
    public IReadOnlyDictionary<string, string> Marker { get; init; } = new Dictionary<string, string>();
}

/// <summary>
/// Hashes the engine pinned from signed requests (<c>%ProgramData%\DMS\Freeze\recovery-pins.json</c>, outside the volume the runner can
/// change). Before arming a boot the files are compared with these pins, not with the manifests next to them, which anyone who can write
/// <c>\DMSRecovery</c> could rewrite together with the file.
/// </summary>
public sealed record RecoveryPins
{
    public string? WinPeSha256 { get; init; }

    public string? SdiSha256 { get; init; }

    public IReadOnlyDictionary<string, string> Images { get; init; } = new Dictionary<string, string>();
}

/// <summary>Brings a centrally built image (downloaded by the agent) into <c>\DMSRecovery\images</c> as baseline <see cref="Id"/>.</summary>
public sealed record ImportImageRequest
{
    public required string Id { get; init; }

    public required string SourcePath { get; init; }

    /// <summary>From the signed request: the file must hash to exactly this.</summary>
    public required string Sha256 { get; init; }

    public int ImageIndex { get; init; } = 1;

    public string? ImageName { get; init; }

    public string? OsBuild { get; init; }

    /// <summary>True for a sysprep-generalized golden image (deployable to any PC), false for a copy of this PC.</summary>
    public bool Generalized { get; init; }

    public string? RequestedBy { get; init; }
}

/// <summary>Brings a centrally built WinPE (boot.wim + boot.sdi) into <c>\DMSRecovery\winpe</c>.</summary>
public sealed record ImportWinPeRequest
{
    public required string WimPath { get; init; }

    public required string WimSha256 { get; init; }

    public required string SdiPath { get; init; }

    public required string SdiSha256 { get; init; }

    public string Architecture { get; init; } = "amd64";

    public string? BootSigner { get; init; }

    public string? RequestedBy { get; init; }
}

/// <summary>Files for a generalized deploy, staged by the agent; copied into <c>\DMSRecovery\stage</c> when the request is armed.</summary>
public sealed record PersonalizeRequest
{
    public required string UnattendPath { get; init; }

    public required string BootstrapDirectory { get; init; }

    public string? DriversDirectory { get; init; }

    public bool Bcdboot { get; init; } = true;

    public bool BootEx { get; init; }

    public IReadOnlyDictionary<string, string> Marker { get; init; } = new Dictionary<string, string>();
}

/// <summary>One step the WinPE runner recorded.</summary>
public sealed record RunnerStep(string Name, bool Ok, string? Detail = null, DateTimeOffset? At = null);

/// <summary><c>\DMSRecovery\result.json</c>, written by the WinPE runner. <c>ReportedAt</c> is set by the engine once it has reported the result.</summary>
public sealed record RecoveryResult
{
    public string Op { get; init; } = string.Empty;

    public string Nonce { get; init; } = string.Empty;

    public bool Ok { get; init; }

    public string? Message { get; init; }

    public DateTimeOffset? StartedAt { get; init; }

    public DateTimeOffset? FinishedAt { get; init; }

    public string? BaselineId { get; init; }

    public bool? ImageHashVerified { get; init; }

    public IReadOnlyList<RunnerStep> Steps { get; init; } = Array.Empty<RunnerStep>();

    public DateTimeOffset? ReportedAt { get; init; }
}

// ---- requests and status ---------------------------------------------------------------------------------------------------------------

public sealed record CaptureRequest
{
    public required string BaselineId { get; init; }

    public string? Volume { get; init; }

    public bool DryRun { get; init; }

    public string? RequestedBy { get; init; }

    public string? Note { get; init; }
}

public sealed record ReimageRequest
{
    public string? Volume { get; init; }

    public string? BaselineId { get; init; }

    public bool DryRun { get; init; }

    public string? RequestedBy { get; init; }

    /// <summary><c>suspend</c> (default; unattended) or <c>recovery_key</c> (attended, no unattended BitLocker handling).</summary>
    public string BitLockerUnlock { get; init; } = "suspend";

    /// <summary>Top level folders (relative to the volume, e.g. <c>Persistent</c>) the re-image must not touch, besides <c>DMSRecovery</c>.</summary>
    public IReadOnlyList<string> KeepPaths { get; init; } = Array.Empty<string>();

    /// <summary>The operator has confirmed that the BitLocker recovery key is escrowed (checked by the backend; the engine cannot know).</summary>
    public bool KeyEscrowConfirmed { get; init; }

    /// <summary>Required to put a generalized image on this PC; refused for a specialized capture (it is restored as it is).</summary>
    public PersonalizeRequest? Personalize { get; init; }

    /// <summary>Refuse the request while BitLocker is on or in progress (golden image deployment v1: the WinPE boot would ask for the recovery key).</summary>
    public bool RequireBitLockerOff { get; init; }
}

public sealed record RecoveryBootOnceRequest
{
    public string? RequestedBy { get; init; }

    public bool DryRun { get; init; }
}

/// <summary>What <c>recovery status</c> reports (and the provider's details).</summary>
public sealed class RecoveryStatus
{
    public string HostVolume { get; init; } = string.Empty;

    public bool WinPePresent { get; init; }

    public WinPeManifest? WinPe { get; init; }

    public IReadOnlyList<BaselineManifest> Baselines { get; init; } = Array.Empty<BaselineManifest>();

    public PendingOp? Pending { get; init; }

    public RecoveryResult? LastResult { get; init; }

    public string? EntryId { get; init; }

    public bool BootSequenceArmed { get; init; }

    public string BitLocker { get; init; } = "unknown";

    public IReadOnlyList<string> Problems { get; init; } = Array.Empty<string>();
}

/// <summary>Outcome of capture, build and request operations: ordered steps and, when it failed, the reason. <see cref="DryRun"/> steps have <c>Status = planned</c>.</summary>
public sealed record RecoveryStep(string Name, string Status, string Detail);

public sealed class RecoveryOperationResult
{
    public bool Ok { get; init; }

    public bool DryRun { get; init; }

    public string? ErrorCode { get; init; }

    public string? Error { get; init; }

    public IReadOnlyList<RecoveryStep> Steps { get; init; } = Array.Empty<RecoveryStep>();

    /// <summary>True when the operation armed a one-time boot: the PC has to restart for it to happen (the caller restarts it or tells the operator).</summary>
    public bool RestartRequired { get; init; }

    [JsonIgnore]
    public IReadOnlyDictionary<string, object?>? Details { get; init; }
}

/// <summary>Tunables. The numbers are provisional placeholders until the lab measures them (see the design document).</summary>
public sealed record RecoveryOptions
{
    /// <summary>Volume that holds <c>\DMSRecovery</c>; <c>null</c> = the system drive.</summary>
    public string? HostVolume { get; init; }

    /// <summary>Free space that must remain on the host volume after a capture, in MB (provisional).</summary>
    public int CaptureReserveMb { get; init; } = 2048;

    /// <summary>Free space the WinPE build needs in its work folder, in MB (provisional; a stock WinPE is a few hundred MB).</summary>
    public int BuildFreeMb { get; init; } = 2048;

    /// <summary>Hash the baseline and WinPE files in the preflight and before arming a boot. Turn off only to measure what it costs.</summary>
    public bool VerifyHashes { get; init; } = true;

    /// <summary>Work folder of <c>build-winpe</c> (<c>null</c> = <c>%ProgramData%\DMS\Freeze\recovery-build</c>).</summary>
    public string? BuildWorkDirectory { get; init; }

    /// <summary>The runner script copied into the WinPE (<c>null</c> = <c>recovery\winpe\dms-recovery-runner.ps1</c> next to the console).</summary>
    public string? RunnerScriptPath { get; init; }

    /// <summary>The loader written into the WinPE, which runs the staged runner (<c>null</c> = <c>recovery\winpe\dms-recovery-loader.ps1</c> next to the console).</summary>
    public string? LoaderScriptPath { get; init; }

    /// <summary>Pinned hashes (<c>null</c> = <c>%ProgramData%\DMS\Freeze\recovery-pins.json</c>).</summary>
    public string? PinsPath { get; init; }
}
