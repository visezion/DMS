using System.Runtime.InteropServices;

namespace Dms.Agent.Core.Patch;

/// <summary>
/// The Windows Update Agent through its COM automation API (<c>Microsoft.Update.Session</c>), late bound: no PowerShell, no interop assembly.
/// Reference: https://learn.microsoft.com/windows/win32/wua_sdk/windows-update-agent--wua--api-reference
/// (IUpdateSession, IUpdateSearcher.Search, IUpdateDownloader, IUpdateInstaller, ISystemInformation.RebootRequired).
/// <para>Never instantiated by the tests or on a development host: the unit tests use a fake <see cref="IWindowsUpdateClient"/>. It is
/// exercised only in the lab plan (docs/strategy/PATCH_MANAGEMENT.md section 8).</para>
/// <para>The agent runs as SYSTEM on the device itself, which is what IUpdateInstaller.Install requires (it fails with E_ACCESSDENIED when called
/// remotely). Updates are installed one at a time so each has its own result and progress step; the synchronous Download/Install calls are
/// used (the asynchronous BeginInstall needs COM callback objects, left as a follow-up).</para>
/// </summary>
internal sealed class WuaComClient : IWindowsUpdateClient
{
    public const string SearchCriteria = "IsInstalled=0 and IsHidden=0";

    private static dynamic CreateSession() =>
        Activator.CreateInstance(Type.GetTypeFromProgID("Microsoft.Update.Session", throwOnError: true)!)!;

    public Task<IReadOnlyList<PatchUpdateInfo>> SearchPendingAsync(CancellationToken cancellationToken) =>
        Task.Run<IReadOnlyList<PatchUpdateInfo>>(() =>
        {
            dynamic session = CreateSession();
            dynamic searcher = session.CreateUpdateSearcher();
            dynamic result = searcher.Search(SearchCriteria);
            var list = new List<PatchUpdateInfo>();
            foreach (dynamic update in result.Updates)
            {
                cancellationToken.ThrowIfCancellationRequested();
                list.Add(Map(update));
            }

            return list;
        }, cancellationToken);

    public Task<IReadOnlyList<PatchHistoryEntry>> GetHistoryAsync(int max, CancellationToken cancellationToken) =>
        Task.Run<IReadOnlyList<PatchHistoryEntry>>(() =>
        {
            dynamic session = CreateSession();
            dynamic searcher = session.CreateUpdateSearcher();
            int total = (int)searcher.GetTotalHistoryCount();
            int count = Math.Clamp(Math.Min(total, max), 0, 200);
            var list = new List<PatchHistoryEntry>();
            if (count == 0)
            {
                return list;
            }

            dynamic history = searcher.QueryHistory(0, count);
            foreach (dynamic entry in history)
            {
                string? id = null;
                try { id = (string)entry.UpdateIdentity.UpdateID; } catch { /* some entries (definitions) carry no identity */ }
                DateTimeOffset? date = null;
                try { date = new DateTimeOffset(((DateTime)entry.Date).ToUniversalTime(), TimeSpan.Zero); } catch { }
                list.Add(new PatchHistoryEntry(
                    (string)entry.Title,
                    id,
                    (int)entry.Operation == 1 ? "install" : (int)entry.Operation == 2 ? "uninstall" : "other",
                    WuaMapping.ResultCodeName((int)entry.ResultCode),
                    (int)entry.HResult,
                    date));
            }

            return list;
        }, cancellationToken);

    public Task<PatchInstallOutcome> DownloadAndInstallAsync(IReadOnlyList<PatchUpdateInfo> updates, IProgress<PatchProgress>? progress, CancellationToken cancellationToken) =>
        Task.Run(() =>
        {
            dynamic session = CreateSession();
            var items = new List<PatchInstallItemResult>();
            bool reboot = false;

            // WUA needs its own IUpdate objects (not our records): search again and pick the same ids.
            dynamic searcher = session.CreateUpdateSearcher();
            dynamic found = searcher.Search(SearchCriteria);
            var byId = new Dictionary<string, dynamic>(StringComparer.OrdinalIgnoreCase);
            foreach (dynamic u in found.Updates)
            {
                byId[(string)u.Identity.UpdateID] = u;
            }

            int index = 0;
            foreach (PatchUpdateInfo info in updates)
            {
                cancellationToken.ThrowIfCancellationRequested();
                index++;
                if (!byId.TryGetValue(info.UpdateId, out dynamic? update))
                {
                    items.Add(new PatchInstallItemResult(info.UpdateId, info.KbArticles, info.Title, 4, unchecked((int)0x80240024), false, "The update is no longer offered by Windows Update (WU_E_NO_UPDATE)."));
                    continue;
                }

                try
                {
                    if (!(bool)update.EulaAccepted)
                    {
                        update.AcceptEula();
                    }

                    dynamic collection = Activator.CreateInstance(Type.GetTypeFromProgID("Microsoft.Update.UpdateColl", throwOnError: true)!)!;
                    collection.Add(update);

                    if (!(bool)update.IsDownloaded)
                    {
                        progress?.Report(new PatchProgress("downloading", index, updates.Count, info.Title));
                        dynamic downloader = session.CreateUpdateDownloader();
                        downloader.Updates = collection;
                        dynamic dl = downloader.Download();
                        int dlCode = (int)dl.ResultCode;
                        if (dlCode is not (2 or 3))
                        {
                            items.Add(new PatchInstallItemResult(info.UpdateId, info.KbArticles, info.Title, dlCode, (int)dl.HResult, false, "download " + WuaMapping.ResultCodeName(dlCode)));
                            continue;
                        }
                    }

                    progress?.Report(new PatchProgress("installing", index, updates.Count, info.Title));
                    dynamic installer = session.CreateUpdateInstaller();
                    installer.Updates = collection;
                    installer.AllowSourcePrompts = false;
                    installer.ForceQuiet = true;
                    dynamic res = installer.Install();
                    int code = (int)res.ResultCode;
                    bool needsReboot = (bool)res.RebootRequired;
                    reboot |= needsReboot;
                    items.Add(new PatchInstallItemResult(info.UpdateId, info.KbArticles, info.Title, code, (int)res.HResult, needsReboot,
                        code is 2 or 3 ? null : "install " + WuaMapping.ResultCodeName(code)));
                }
                catch (COMException ex)
                {
                    items.Add(new PatchInstallItemResult(info.UpdateId, info.KbArticles, info.Title, 4, ex.HResult, false, "Windows Update error 0x" + ex.HResult.ToString("X8")));
                }
            }

            progress?.Report(new PatchProgress("done", updates.Count, updates.Count, null));
            return new PatchInstallOutcome(items, reboot || IsRebootRequired());
        }, cancellationToken);

    public bool IsRebootRequired()
    {
        try
        {
            dynamic info = Activator.CreateInstance(Type.GetTypeFromProgID("Microsoft.Update.SystemInfo", throwOnError: true)!)!;
            return (bool)info.RebootRequired;
        }
        catch
        {
            return false;
        }
    }

    private static PatchUpdateInfo Map(dynamic update)
    {
        var categories = new List<string>();
        foreach (dynamic c in update.Categories)
        {
            categories.Add((string)c.Name);
        }

        var kbs = new List<string>();
        foreach (dynamic k in update.KBArticleIDs)
        {
            kbs.Add((string)k);
        }

        DateTimeOffset? release = null;
        try { release = new DateTimeOffset(((DateTime)update.LastDeploymentChangeTime).ToUniversalTime(), TimeSpan.Zero); } catch { }
        long size = 0;
        try { size = (long)(decimal)update.MaxDownloadSize; } catch { }
        int rebootBehavior = -1;
        bool input = false;
        try
        {
            rebootBehavior = (int)update.InstallationBehavior.RebootBehavior;
            input = (bool)update.InstallationBehavior.CanRequestUserInput;
        }
        catch
        {
        }

        return new PatchUpdateInfo(
            (string)update.Identity.UpdateID,
            (int)update.Identity.RevisionNumber,
            WuaMapping.NormalizeKbs(kbs),
            (string)update.Title,
            WuaMapping.Classify(categories),
            WuaMapping.NormalizeSeverity((string?)update.MsrcSeverity),
            size,
            WuaMapping.RebootBehaviorName(rebootBehavior),
            release,
            (bool)update.IsDownloaded,
            input);
    }
}
