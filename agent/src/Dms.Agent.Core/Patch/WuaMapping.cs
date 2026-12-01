namespace Dms.Agent.Core.Patch;

/// <summary>
/// Pure helpers that translate WUA enumerations and category names. Kept out of the COM class so they are testable.
/// Sources: Microsoft Learn, Windows Update Agent API (https://learn.microsoft.com/windows/win32/api/_wua/):
/// IUpdate.MsrcSeverity, IUpdate.Categories, IInstallationBehavior.RebootBehavior (InstallationRebootBehavior), OperationResultCode.
/// </summary>
public static class WuaMapping
{
    /// <summary>InstallationRebootBehavior: 0 irbNeverReboots, 1 irbAlwaysRequiresReboot, 2 irbCanRequestReboot.</summary>
    public static string RebootBehaviorName(int value) => value switch
    {
        0 => "never",
        1 => "always",
        2 => "can_request",
        _ => "unknown",
    };

    /// <summary>OperationResultCode: 0 not started, 1 in progress, 2 succeeded, 3 succeeded with errors, 4 failed, 5 aborted.</summary>
    public static string ResultCodeName(int code) => code switch
    {
        0 => "not_started",
        1 => "in_progress",
        2 => "succeeded",
        3 => "succeeded_with_errors",
        4 => "failed",
        5 => "aborted",
        _ => "unknown",
    };

    /// <summary>
    /// Picks one stable classification out of the update's category names (WUA lists product and classification categories together).
    /// Returns one of: critical, security, definition, driver, feature, rollup, service_pack, tool, update, other.
    /// </summary>
    public static string Classify(IEnumerable<string> categoryNames)
    {
        var names = categoryNames.Select(n => (n ?? string.Empty).Trim().ToLowerInvariant()).ToList();
        if (names.Any(n => n.Contains("critical updates"))) { return "critical"; }
        if (names.Any(n => n.Contains("security updates"))) { return "security"; }
        if (names.Any(n => n.Contains("definition updates"))) { return "definition"; }
        if (names.Any(n => n.Contains("drivers") || n == "driver")) { return "driver"; }
        if (names.Any(n => n.Contains("upgrades") || n.Contains("feature packs"))) { return "feature"; }
        if (names.Any(n => n.Contains("update rollups"))) { return "rollup"; }
        if (names.Any(n => n.Contains("service packs"))) { return "service_pack"; }
        if (names.Any(n => n.Contains("tools"))) { return "tool"; }
        if (names.Any(n => n == "updates")) { return "update"; }
        return "other";
    }

    /// <summary>MSRC severity as WUA reports it (Critical, Important, Moderate, Low, or empty) in lower case, or null.</summary>
    public static string? NormalizeSeverity(string? msrc)
    {
        string v = (msrc ?? string.Empty).Trim().ToLowerInvariant();
        return v is "critical" or "important" or "moderate" or "low" ? v : null;
    }

    /// <summary>KB numbers as "KB1234567" (WUA returns only digits).</summary>
    public static IReadOnlyList<string> NormalizeKbs(IEnumerable<string> raw) =>
        raw.Select(k => (k ?? string.Empty).Trim())
           .Where(k => k.Length > 0)
           .Select(k => k.StartsWith("KB", StringComparison.OrdinalIgnoreCase) ? "KB" + k[2..] : "KB" + k)
           .Distinct(StringComparer.OrdinalIgnoreCase)
           .ToList();

    /// <summary>Which of <paramref name="available"/> the server approved. An approval matches by update id first, then by KB.</summary>
    public static List<PatchUpdateInfo> SelectApproved(IReadOnlyList<PatchUpdateInfo> available, IReadOnlyList<ApprovedUpdate> approved)
    {
        var selected = new List<PatchUpdateInfo>();
        foreach (PatchUpdateInfo update in available)
        {
            bool match = approved.Any(a =>
                (!string.IsNullOrWhiteSpace(a.UpdateId) && string.Equals(a.UpdateId, update.UpdateId, StringComparison.OrdinalIgnoreCase))
                || (!string.IsNullOrWhiteSpace(a.Kb) && update.KbArticles.Contains(WuaMapping.NormalizeKbs([a.Kb!])[0], StringComparer.OrdinalIgnoreCase)));
            if (match && !update.NeedsUserInput)
            {
                selected.Add(update);
            }
        }

        return selected;
    }
}
