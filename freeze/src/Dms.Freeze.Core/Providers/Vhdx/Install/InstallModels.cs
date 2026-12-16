using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary>The phases of an installation, in order (NATIVE_INSTALL_DESIGN.md section 2). The percent range of each is fixed so that every front end shows the same bar.</summary>
public static class InstallPhases
{
    public const string Preflight = "preflight";
    public const string Snapshot = "snapshot";
    public const string Capture = "capture";
    public const string CreateVhdx = "create_vhdx";
    public const string Apply = "apply";
    public const string BcdReady = "bcd_ready";
    public const string Provision = "provision";
    public const string ServiceOs = "service_os";
    public const string Cleanup = "cleanup";
    public const string Done = "done";

    private static readonly (string Phase, int From, int To)[] Ranges =
    [
        (Preflight, 0, 3), (Snapshot, 3, 6), (Capture, 6, 45), (CreateVhdx, 45, 50), (Apply, 50, 85),
        (BcdReady, 85, 88), (Provision, 88, 94), (ServiceOs, 94, 97), (Cleanup, 97, 100), (Done, 100, 100),
    ];

    /// <summary>The overall percent for <paramref name="share"/> percent (0-100) of <paramref name="phase"/>.</summary>
    public static int Overall(string phase, int share)
    {
        foreach ((string name, int from, int to) in Ranges)
        {
            if (name == phase)
            {
                return from + (int)Math.Round((to - from) * Math.Clamp(share, 0, 100) / 100.0);
            }
        }

        return 0;
    }
}

/// <summary>One progress report: the console prints it as <c>phase=capture percent=37</c>.</summary>
public sealed record InstallProgress(string Phase, int Percent, string? Detail = null)
{
    public string Line() => $"phase={Phase} percent={Percent}";
}

/// <summary>A shadow copy of the system volume, exposed at a folder (a link) so that DISM can read it.</summary>
public sealed record ShadowCopy(string Id, string DevicePath, string CapturePath);

/// <summary>Facts about the machine that <see cref="Dms.Freeze.Core.Abstractions.ISystemInfo"/> does not give.</summary>
public sealed record InstallFacts
{
    public bool? PendingReboot { get; init; }

    /// <summary><c>true</c> when the system volume is a dynamic-disk volume (Get-Partition cannot see it); <c>null</c> when it could not be read.</summary>
    public bool? DynamicDisk { get; init; }

    /// <summary>The physical disk's health as Windows reports it (<c>Healthy</c>, <c>Warning</c>, <c>Unhealthy</c>); <c>null</c> when unknown.</summary>
    public string? DiskHealth { get; init; }

    public bool? TpmPresent { get; init; }

    public long? PageFileMb { get; init; }

    /// <summary>
    /// The combined size of <c>pagefile.sys</c>, <c>hiberfil.sys</c> and <c>swapfile.sys</c> at the root of the system volume (MB). The capture excludes them
    /// (<c>DismImagingService.ExclusionList</c>), so the space rule must not count them as used space. <c>null</c> when it could not be read.
    /// </summary>
    public long? SystemFilesMb { get; init; }

    public string? Error { get; init; }
}

/// <summary>One image of a WIM (<c>dism /Get-WimInfo</c>).</summary>
public sealed record WimImageInfo(int Index, string Name, long SizeBytes);

/// <summary>A volume mounted at a folder for DISM; or the error.</summary>
public sealed record BuilderMount(string? Folder, string? Error)
{
    public bool Ok => Folder is not null && Error is null;
}

public sealed class InstallCheck
{
    [JsonPropertyName("id")] public string Id { get; init; } = string.Empty;

    /// <summary><c>pass</c>, <c>warn</c> or <c>fail</c>.</summary>
    [JsonPropertyName("status")] public string Status { get; init; } = "pass";

    [JsonPropertyName("detail")] public string Detail { get; init; } = string.Empty;

    public static InstallCheck Pass(string id, string detail) => new() { Id = id, Status = "pass", Detail = detail };

    public static InstallCheck Warn(string id, string detail) => new() { Id = id, Status = "warn", Detail = detail };

    public static InstallCheck Fail(string id, string detail) => new() { Id = id, Status = "fail", Detail = detail };
}

public sealed class InstallEstimate
{
    /// <summary>Space the temporary WIM needs on the host volume (removed again at the end).</summary>
    [JsonPropertyName("temp_mb")] public long TempMb { get; set; }

    [JsonPropertyName("minutes")] public int Minutes { get; set; }

    [JsonPropertyName("used_mb")] public long UsedMb { get; set; }

    [JsonPropertyName("vhdx_mb")] public long VhdxMb { get; set; }

    /// <summary>What the host volume needs free to start: used x 1.7 plus the critical host-space threshold and the page file (a fixed VHDX: its full size plus the WIM).</summary>
    [JsonPropertyName("required_free_mb")] public long RequiredFreeMb { get; set; }

    [JsonPropertyName("free_mb")] public long FreeMb { get; set; }

    [JsonPropertyName("fixed_vhdx")] public bool Fixed { get; set; }
}

/// <summary>The answer of <c>dmsfreeze vhdx preflight --json</c> (and the agent job <c>protection_native_preflight</c>).</summary>
public sealed class PreflightReport
{
    [JsonPropertyName("schema")] public string Schema { get; init; } = "dms.native-preflight/1";

    [JsonPropertyName("checks")] public List<InstallCheck> Checks { get; init; } = new();

    [JsonPropertyName("can_convert")] public bool CanConvert { get; set; }

    [JsonPropertyName("host_volume")] public string? HostVolume { get; set; }

    [JsonPropertyName("estimate")] public InstallEstimate Estimate { get; set; } = new();

    /// <summary>Set when an earlier conversion was interrupted: <c>convert</c> continues it (or <c>convert --abort</c> cleans it up).</summary>
    [JsonPropertyName("resumable_phase")] public string? ResumablePhase { get; set; }

    [JsonPropertyName("already_installed")] public bool AlreadyInstalled { get; set; }
}

/// <summary>What was asked of an installation.</summary>
public sealed record InstallRequest
{
    /// <summary><c>convert</c> or <c>image</c>.</summary>
    public string Mode { get; init; } = InstallState.ModeConvert;

    public bool Fixed { get; init; }

    public bool DryRun { get; init; }

    /// <summary>The volume that holds <c>\DMSNative</c>; default: the system volume.</summary>
    public string? HostVolume { get; init; }

    public int KeepVersions { get; init; } = 2;

    /// <summary>The image path: the WIM, the index in it, the optional unattend file, the optional folder with the DMS install files, the virtual size.</summary>
    public string? WimPath { get; init; }

    public int WimIndex { get; init; } = 1;

    public string? UnattendPath { get; init; }

    public string? StageDirectory { get; init; }

    public long? SizeGb { get; init; }

    /// <summary>The console program the service-OS helper task runs (<c>dmsfreeze.exe</c>); default: the running one.</summary>
    public string? ConsolePath { get; init; }
}

/// <summary>
/// The durable record of an installation, <c>\DMSNative\install-state.json</c>. Every phase checks it, so a re-run after any interruption (power loss, the
/// agent or the console stopped) continues where it stopped, or cleans up. Written with write-through before and after each phase.
/// </summary>
public sealed class InstallState
{
    public const string ModeConvert = "convert";
    public const string ModeImage = "image";

    [JsonPropertyName("mode")] public string Mode { get; set; } = ModeConvert;

    [JsonPropertyName("host_volume")] public string HostVolume { get; set; } = string.Empty;

    [JsonPropertyName("fixed")] public bool Fixed { get; set; }

    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }

    [JsonPropertyName("updated_at")] public DateTimeOffset UpdatedAt { get; set; }

    /// <summary>The phase that runs now, or the last one that ran (<c>done</c> at the end).</summary>
    [JsonPropertyName("phase")] public string Phase { get; set; } = InstallPhases.Preflight;

    [JsonPropertyName("percent")] public int Percent { get; set; }

    [JsonPropertyName("shadow_id")] public string? ShadowId { get; set; }

    [JsonPropertyName("shadow_link")] public string? ShadowLink { get; set; }

    [JsonPropertyName("wim_path")] public string? WimPath { get; set; }

    /// <summary>The WIM was captured completely (DISM returned success): the snapshot and capture phases are not repeated.</summary>
    [JsonPropertyName("wim_complete")] public bool WimComplete { get; set; }

    /// <summary>The image path's WIM belongs to the operator: it is never deleted.</summary>
    [JsonPropertyName("wim_is_temporary")] public bool WimIsTemporary { get; set; }

    [JsonPropertyName("wim_index")] public int WimIndex { get; set; } = 1;

    [JsonPropertyName("unattend")] public string? Unattend { get; set; }

    [JsonPropertyName("stage")] public string? Stage { get; set; }

    [JsonPropertyName("vhdx_path")] public string? VhdxPath { get; set; }

    [JsonPropertyName("vhdx_size_mb")] public long VhdxSizeMb { get; set; }

    /// <summary>The image was applied and the VHDX detached.</summary>
    [JsonPropertyName("vhdx_applied")] public bool VhdxApplied { get; set; }

    [JsonPropertyName("offline_fixed")] public bool OfflineFixed { get; set; }

    /// <summary>From here on a failure is not rolled back by the installer: the layout exists and <c>vhdx provision --undo</c> (or the service-OS undo) removes it.</summary>
    [JsonPropertyName("provisioned")] public bool Provisioned { get; set; }

    /// <summary>The baseline has <c>Netlogon\Parameters\DisablePasswordChange = 1</c> (domain-joined PC: the machine account password must not change, see <see cref="DomainTrust"/>).</summary>
    [JsonPropertyName("domain_password_change_disabled")] public bool DomainPasswordChangeDisabled { get; set; }

    [JsonPropertyName("helper_installed")] public bool HelperInstalled { get; set; }

    [JsonPropertyName("services_disabled")] public bool ServicesDisabled { get; set; }

    [JsonPropertyName("console_path")] public string? ConsolePath { get; set; }

    [JsonPropertyName("keep_versions")] public int KeepVersions { get; set; } = 2;

    [JsonPropertyName("attempts")] public int Attempts { get; set; }

    [JsonPropertyName("last_error")] public string? LastError { get; set; }
}

/// <summary>The outcome of <c>convert</c> / <c>build-baseline</c> / <c>convert --abort</c> / <c>uninstall --request</c>.</summary>
public sealed class InstallResult
{
    public bool Ok => Error is null;

    public bool DryRun { get; init; }

    public string? Error { get; init; }

    /// <summary>The phase that failed (or <c>done</c>).</summary>
    public string Phase { get; init; } = InstallPhases.Preflight;

    public bool RestartNeeded { get; init; }

    /// <summary>True when the failure left the machine as it was (temporary files removed); false after provisioning.</summary>
    public bool RolledBack { get; init; }

    public PreflightReport? Preflight { get; init; }

    /// <summary>True when the baseline has <c>DisablePasswordChange = 1</c> (a domain-joined PC keeps its domain trust across restores).</summary>
    public bool DomainPasswordChangeDisabled { get; init; }

    public List<ProvisionStep> Steps { get; } = new();
}

/// <summary>A request for the service-OS helper, <c>\DMSNative\pending-service-op.json</c> (written by <c>vhdx uninstall --request</c>).</summary>
public sealed class ServiceOpRequest
{
    public const string OpUndo = "undo";

    [JsonPropertyName("op")] public string Op { get; set; } = OpUndo;

    [JsonPropertyName("requested_at")] public DateTimeOffset RequestedAt { get; set; }

    [JsonPropertyName("requested_by")] public string? RequestedBy { get; set; }
}

/// <summary>What the service-OS helper did, <c>\DMSNative\persist\service-op-result.json</c> (read and reported by the engine).</summary>
public sealed class ServiceOpResult
{
    [JsonPropertyName("op")] public string Op { get; set; } = ServiceOpRequest.OpUndo;

    [JsonPropertyName("ok")] public bool Ok { get; set; }

    [JsonPropertyName("message")] public string Message { get; set; } = string.Empty;

    [JsonPropertyName("requested_at")] public DateTimeOffset? RequestedAt { get; set; }

    [JsonPropertyName("requested_by")] public string? RequestedBy { get; set; }

    [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; set; }

    [JsonPropertyName("finished_at")] public DateTimeOffset FinishedAt { get; set; }

    [JsonPropertyName("steps")] public List<string> Steps { get; set; } = new();

    /// <summary>Set by the engine when it has reported the result (an event), so that it is reported once.</summary>
    [JsonPropertyName("reported_at")] public DateTimeOffset? ReportedAt { get; set; }
}
