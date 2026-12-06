namespace Dms.Agent.Core.Lockdown;

public sealed record BlockedFileSummary(string File, string? Sha256, string? Process, int WouldBlock, int Blocked, DateTimeOffset LastSeenUtc, bool DmsComponent);

/// <summary>Bounded summary of events 3076 (would block, audit) and 3077 (blocked, enforced).</summary>
public sealed class CodeIntegritySummary
{
    public int WindowHours { get; init; }
    public int EventsScanned { get; init; }
    public bool Truncated { get; init; }
    public int WouldBlockTotal { get; init; }
    public int BlockedTotal { get; init; }
    public int DistinctFiles { get; init; }
    public int DmsComponentWouldBlock { get; init; }
    public int DmsComponentBlocked { get; init; }
    public IReadOnlyList<BlockedFileSummary> Top { get; init; } = [];
    public IReadOnlyDictionary<string, int> ByPolicy { get; init; } = new Dictionary<string, int>();

    public Dictionary<string, object?> ToReport() => new()
    {
        ["window_hours"] = WindowHours,
        ["events_scanned"] = EventsScanned,
        ["truncated"] = Truncated,
        ["would_block_total"] = WouldBlockTotal,
        ["blocked_total"] = BlockedTotal,
        ["distinct_files"] = DistinctFiles,
        ["dms_component_would_block"] = DmsComponentWouldBlock,
        ["dms_component_blocked"] = DmsComponentBlocked,
        ["by_policy"] = ByPolicy,
        ["top"] = Top.Select(t => new Dictionary<string, object?>
        {
            ["file"] = t.File,
            ["sha256_authenticode"] = t.Sha256,
            ["process"] = t.Process,
            ["would_block"] = t.WouldBlock,
            ["blocked"] = t.Blocked,
            ["last_seen_utc"] = t.LastSeenUtc.ToString("O"),
            ["dms_component"] = t.DmsComponent,
        }).ToList(),
    };
}

/// <summary>Turns raw Code Integrity events into the bounded report. The limits keep the check-in small however noisy the device is.</summary>
public static class CodeIntegrityEventSummarizer
{
    public const int MaxTop = 25;
    public const int DefaultTop = 10;
    public const int MaxEventsScanned = 5000;
    public const int MaxWindowHours = 24 * 14;
    public const int MaxStringLength = 260;

    public static CodeIntegritySummary Summarize(
        IReadOnlyList<CodeIntegrityEvent> events,
        bool truncated,
        int windowHours,
        int top,
        IReadOnlyList<string> dmsPathPrefixes,
        string? onlyPolicyId = null)
    {
        top = Math.Clamp(top, 1, MaxTop);
        string? policyFilter = onlyPolicyId is null ? null : CiToolOutputParser.NormalizeId(onlyPolicyId);
        var byFile = new Dictionary<string, (string File, string? Sha, string? Proc, int Would, int Blocked, DateTimeOffset Last, bool Dms)>(StringComparer.OrdinalIgnoreCase);
        var byPolicy = new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase);
        int would = 0, blocked = 0, dmsWould = 0, dmsBlocked = 0, scanned = 0;
        string[] prefixes = dmsPathPrefixes.Select(NormalizePrefix).Where(p => p.Length > 0).ToArray();

        foreach (CodeIntegrityEvent ev in events)
        {
            if (ev.EventId is not (3076 or 3077))
            {
                continue;
            }

            if (scanned >= MaxEventsScanned)
            {
                truncated = true;
                break;
            }

            scanned++;

            string policy = CiToolOutputParser.NormalizeId(Get(ev, "PolicyGUID", "PolicyId", "PolicyID"));
            if (policyFilter is not null && policy != policyFilter)
            {
                continue;
            }

            string file = Clip(Get(ev, "File Name", "FileName"));
            if (file.Length == 0)
            {
                file = "(unknown)";
            }

            string? sha = Get(ev, "SHA256 Hash", "Sha256Hash") is { Length: > 0 } s ? Clip(s) : null;
            string? proc = Get(ev, "Process Name", "ProcessName") is { Length: > 0 } pr ? Clip(pr) : null;
            bool dms = IsUnder(file, prefixes);
            bool isBlock = ev.EventId == 3077;
            if (isBlock) { blocked++; if (dms) dmsBlocked++; } else { would++; if (dms) dmsWould++; }
            byPolicy[policy.Length == 0 ? "(unknown)" : policy] = byPolicy.GetValueOrDefault(policy.Length == 0 ? "(unknown)" : policy) + 1;

            string key = sha ?? file;
            byFile.TryGetValue(key, out var cur);
            byFile[key] = (cur.File ?? file, cur.Sha ?? sha, cur.Proc ?? proc,
                cur.Would + (isBlock ? 0 : 1), cur.Blocked + (isBlock ? 1 : 0),
                cur.Last > ev.TimeUtc ? cur.Last : ev.TimeUtc, (cur.Dms) || dms);
        }

        List<BlockedFileSummary> ranked = byFile.Values
            .OrderByDescending(v => v.Would + v.Blocked).ThenByDescending(v => v.Last).ThenBy(v => v.File, StringComparer.OrdinalIgnoreCase)
            .Take(top)
            .Select(v => new BlockedFileSummary(v.File, v.Sha, v.Proc, v.Would, v.Blocked, v.Last, v.Dms))
            .ToList();

        return new CodeIntegritySummary
        {
            WindowHours = Math.Clamp(windowHours, 1, MaxWindowHours),
            EventsScanned = scanned,
            Truncated = truncated,
            WouldBlockTotal = would,
            BlockedTotal = blocked,
            DistinctFiles = byFile.Count,
            DmsComponentWouldBlock = dmsWould,
            DmsComponentBlocked = dmsBlocked,
            Top = ranked,
            ByPolicy = byPolicy,
        };
    }

    private static string Get(CodeIntegrityEvent ev, params string[] names)
    {
        foreach (string n in names)
        {
            if (ev.Data.TryGetValue(n, out string? v) && v is not null)
            {
                return v;
            }
        }

        return string.Empty;
    }

    private static string Clip(string text) => text.Length <= MaxStringLength ? text : text[..MaxStringLength];

    private static string NormalizePrefix(string pattern) => pattern.TrimEnd('*').TrimEnd('\\').ToLowerInvariant();

    /// <summary>Event file names may be device paths (<c>\Device\HarddiskVolume3\Program Files\...</c>) or drive paths; only the part after "Program Files" style roots is compared.</summary>
    private static bool IsUnder(string file, string[] prefixes)
    {
        string lower = file.ToLowerInvariant();
        foreach (string p in prefixes)
        {
            if (lower.StartsWith(p + "\\", StringComparison.Ordinal))
            {
                return true;
            }

            // Device path form: compare the tail that starts at the first folder of the prefix after the drive.
            int firstSlash = p.IndexOf('\\');
            if (firstSlash > 0 && lower.StartsWith(@"\device\", StringComparison.Ordinal))
            {
                string tail = p[firstSlash..] + "\\";
                if (lower.Contains(tail, StringComparison.Ordinal))
                {
                    return true;
                }
            }
        }

        return false;
    }
}
