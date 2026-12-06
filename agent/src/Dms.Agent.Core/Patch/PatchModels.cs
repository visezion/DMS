namespace Dms.Agent.Core.Patch;

/// <summary>One update the Windows Update Agent (WUA) offers that is not installed yet. Pure data: nothing here talks to COM.</summary>
public sealed record PatchUpdateInfo(
    string UpdateId,
    int RevisionNumber,
    IReadOnlyList<string> KbArticles,
    string Title,
    string Classification,
    string? MsrcSeverity,
    long SizeBytes,
    string RebootBehavior,
    DateTimeOffset? ReleaseDate,
    bool IsDownloaded,
    bool NeedsUserInput);

/// <summary>An entry of the WUA install history.</summary>
public sealed record PatchHistoryEntry(string Title, string? UpdateId, string Operation, string Result, int HResult, DateTimeOffset? Date);

/// <summary>Progress of a scan, download or install, delivered to the optional progress sink.</summary>
public sealed record PatchProgress(string Phase, int Index, int Total, string? UpdateTitle, string? Detail = null);

/// <summary>The result of installing one update. <c>ResultCode</c> uses the WUA OperationResultCode meaning (2 succeeded, 3 succeeded with errors, 4 failed, 5 aborted).</summary>
public sealed record PatchInstallItemResult(string UpdateId, IReadOnlyList<string> KbArticles, string Title, int ResultCode, int HResult, bool RebootRequired, string? Error)
{
    public bool Succeeded => ResultCode is 2 or 3;
}

public sealed record PatchInstallOutcome(IReadOnlyList<PatchInstallItemResult> Items, bool RebootRequired)
{
    public int Succeeded => Items.Count(i => i.Succeeded);
    public int Failed => Items.Count(i => !i.Succeeded);
}

/// <summary>An update the server approved: the WUA update id (preferred) and/or the KB number.</summary>
public sealed record ApprovedUpdate(string? UpdateId, string? Kb);

/// <summary>
/// The Windows Update Agent behind an interface. The production implementation (<see cref="WuaComClient"/>) uses the COM API
/// <c>Microsoft.Update.Session</c>; tests use a fake. Implementations must never throw for "nothing to do".
/// </summary>
public interface IWindowsUpdateClient
{
    /// <summary>Updates that are not installed and not hidden (<c>IsInstalled=0 and IsHidden=0</c>).</summary>
    Task<IReadOnlyList<PatchUpdateInfo>> SearchPendingAsync(CancellationToken cancellationToken);

    Task<IReadOnlyList<PatchHistoryEntry>> GetHistoryAsync(int max, CancellationToken cancellationToken);

    /// <summary>Downloads and installs exactly the given updates, one at a time (progress per update). Never reboots.</summary>
    Task<PatchInstallOutcome> DownloadAndInstallAsync(IReadOnlyList<PatchUpdateInfo> updates, IProgress<PatchProgress>? progress, CancellationToken cancellationToken);

    /// <summary>True when Windows says a restart is needed to finish an update (<c>ISystemInformation.RebootRequired</c>).</summary>
    bool IsRebootRequired();
}

/// <summary>The few Windows Update policy values the agent writes. Abstracted so tests never touch the registry.</summary>
public interface IWuPolicyStore
{
    /// <summary>Current value or <c>null</c> when it does not exist. <paramref name="subKey"/> is relative to HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate.</summary>
    object? Get(string subKey, string name);

    void SetDword(string subKey, string name, int value);

    void SetString(string subKey, string name, string value);

    void Delete(string subKey, string name);
}

/// <summary>Free space on the system volume (a fake in tests).</summary>
public interface IPatchDiskProbe
{
    long? FreeBytesOnSystemVolume();
}

public sealed class SystemPatchDiskProbe : IPatchDiskProbe
{
    public long? FreeBytesOnSystemVolume()
    {
        try
        {
            string root = Path.GetPathRoot(Environment.SystemDirectory) ?? "C:\\";
            return new DriveInfo(root).AvailableFreeSpace;
        }
        catch
        {
            return null;
        }
    }
}
