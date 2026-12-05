namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>Finds the Windows loader entry the DMS entries are copied from, and the DMS entries themselves. Used by the provisioning and by the provider (also inside the VHDX OS).</summary>
public static class BootEntryLocator
{
    public const string DescriptionPrefix = "DMS Native Protection (";

    public static bool IsWindowsLoader(BootEntry? entry) =>
        entry is { Kind: BootEntryKind.OsLoader, Path: { } path } && path.Contains("winload", StringComparison.OrdinalIgnoreCase); // \WINDOWS\system32\winload.efi is the same file

    public static bool IsDmsEntry(BootEntry entry, IEnumerable<string?> ownIds) =>
        ownIds.Any(id => BcdIds.Equal(id, entry.Id)) || entry.Description?.StartsWith(DescriptionPrefix, StringComparison.Ordinal) == true;

    /// <summary>
    /// Order: the explicit entry, the remembered one, the entry running now (<c>{current}</c>), the default entry, then the single physical Windows loader
    /// (<c>osdevice</c> a partition, not a VHD) that is not a DMS entry. Paths are compared ignoring case and nothing depends on the entry order. Inside the VHDX OS
    /// <c>{current}</c> and the default are DMS entries and are skipped, so the service OS entry (<c>osdevice=partition=E:</c>) qualifies. When none qualifies the
    /// error says what was tried.
    /// </summary>
    public static string? ResolveLoaderSource(string? explicitEntry, string? remembered, IReadOnlyList<string?> ownIds, BootStoreSnapshot snapshot, out string? error)
    {
        error = null;
        if (explicitEntry is not null)
        {
            if (IsWindowsLoader(snapshot.Find(explicitEntry)))
            {
                return snapshot.Find(explicitEntry)!.Id;
            }

            error = $"--source-entry {explicitEntry} is not a Windows loader entry of this boot configuration (an OS loader whose path is winload)";
            return null;
        }

        foreach (string? id in new[] { remembered, snapshot.CurrentId, snapshot.Manager.DefaultId })
        {
            if (id is not null && snapshot.Find(id) is { } entry && IsWindowsLoader(entry) && !IsDmsEntry(entry, ownIds) && entry.OsDeviceVhd is null)
            {
                return entry.Id;
            }
        }

        List<BootEntry> physical = snapshot.OsLoaders.Where(e => IsWindowsLoader(e) && !IsDmsEntry(e, ownIds) && e.OsDeviceVhd is null).ToList();
        if (physical.Count == 1)
        {
            return physical[0].Id;
        }

        string current = snapshot.CurrentId is null
            ? "the running entry could not be determined"
            : $"running entry {snapshot.CurrentId}: {(snapshot.Find(snapshot.CurrentId) is { } c ? $"kind {c.Kind}, path {c.Path ?? "none"}, osdevice {c.OsDevice ?? "none"}" : "not in the store")}";
        error = $"no usable Windows loader entry to copy ({current}; {physical.Count} candidate(s){(physical.Count > 0 ? ": " + string.Join(", ", physical.Select(e => $"{e.Id} \"{e.Description}\"")) : string.Empty)}); pass --source-entry <guid> naming the service OS entry";
        return null;
    }
}
