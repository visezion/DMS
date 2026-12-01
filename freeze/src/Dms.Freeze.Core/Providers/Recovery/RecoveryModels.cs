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
    }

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
}
