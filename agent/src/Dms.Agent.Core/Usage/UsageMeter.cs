using System.Globalization;

namespace Dms.Agent.Core.Usage;

/// <summary>Paths that are never counted: the Windows folder and the DMS agent's own install and data folders.</summary>
public sealed class UsageExclusions
{
    private readonly string[] _prefixes;

    public UsageExclusions(IEnumerable<string> folders)
    {
        _prefixes = folders
            .Where(f => !string.IsNullOrWhiteSpace(f))
            .Select(f => f.Trim().TrimEnd('\\', '/') + "\\")
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToArray();
    }

    public static UsageExclusions Default()
    {
        string programData = Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
        return new UsageExclusions(
        [
            Environment.GetFolderPath(Environment.SpecialFolder.Windows),
            AppContext.BaseDirectory,
            Path.Combine(programData, "DMS"),
        ]);
    }

    public bool IsExcluded(string path)
    {
        foreach (string prefix in _prefixes)
        {
            if (path.StartsWith(prefix, StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }
        }

        return false;
    }
}

/// <summary>
/// The sampling logic of the program usage report. Once a minute <see cref="Sample"/> looks at the processes of interactive sessions:
/// every distinct program path seen gets one more minute (not one per process), every process that was not there at the previous sample
/// counts as one launch. Totals are per local calendar day and cumulative. No user names, command lines or window titles are read.
/// </summary>
public sealed class UsageMeter(
    UsageStateStore store,
    IProcessSource processes,
    IProgramInfoProvider info,
    UsageExclusions exclusions,
    Func<DateTime>? localNow = null)
{
    private readonly Func<DateTime> _localNow = localNow ?? (() => DateTime.Now);

    /// <summary>Takes one sample. Returns the number of distinct programs counted.</summary>
    public int Sample()
    {
        DateTime now = _localNow();
        string today = UsageLimits.DayKey(now);
        IReadOnlyList<ProcessSample> snapshot = processes.Snapshot();

        // The programs of this sample: distinct paths (case-insensitive), with the processes behind each.
        var perPath = new Dictionary<string, (string Path, List<ProcessSample> Processes)>(StringComparer.OrdinalIgnoreCase);
        foreach (ProcessSample sample in snapshot)
        {
            if (string.IsNullOrWhiteSpace(sample.Path) || sample.Path.Length > UsageLimits.MaxPathLength || exclusions.IsExcluded(sample.Path))
            {
                continue;
            }

            if (!perPath.TryGetValue(sample.Path, out var entry))
            {
                entry = (sample.Path, []);
                perPath[sample.Path] = entry;
            }

            entry.Processes.Add(sample);
        }

        // Version info is read outside the lock, once per path (the provider caches it).
        var infos = new Dictionary<string, ProgramInfo>(StringComparer.OrdinalIgnoreCase);
        foreach ((string path, _) in perPath.Values)
        {
            infos[path] = SafeLookup(path);
        }

        HashSet<string> current = snapshot.Select(Key).ToHashSet(StringComparer.Ordinal);

        store.Update(state =>
        {
            var previous = new HashSet<string>(state.Known, StringComparer.Ordinal);
            if (!state.Days.TryGetValue(today, out DayUsage? day))
            {
                day = new DayUsage();
                state.Days[today] = day;
            }

            bool changed = false;
            foreach ((string path, List<ProcessSample> running) in perPath.Values)
            {
                if (!day.Programs.TryGetValue(path, out ProgramUsage? usage))
                {
                    ProgramInfo programInfo = infos[path];
                    usage = new ProgramUsage
                    {
                        Path = path,
                        Exe = Truncate(Path.GetFileName(path), UsageLimits.MaxExeLength) ?? string.Empty,
                        Product = Truncate(programInfo.Product, UsageLimits.MaxTextLength),
                        Publisher = Truncate(programInfo.Publisher, UsageLimits.MaxTextLength),
                    };
                    day.Programs[path] = usage;
                }

                if (usage.Minutes < UsageLimits.MaxMinutesPerDay)
                {
                    usage.Minutes++;
                    changed = true;
                }

                int launches = running.Count(p => !previous.Contains(Key(p)));
                if (launches > 0)
                {
                    usage.Launches = (int)Math.Min(100000L, (long)usage.Launches + launches);
                    changed = true;
                }
            }

            if (changed)
            {
                day.Revision++;
            }

            state.Known = current.ToList();
            TrimPrograms(day, perPath.Keys);
            PruneDays(state, now);
            return 0;
        });

        return perPath.Count;
    }

    /// <summary>Keeps the day's list bounded: at most 300 programs matter, a little slack avoids pruning on every new path.</summary>
    internal static void TrimPrograms(DayUsage day, IEnumerable<string> keep)
    {
        const int Slack = 50;
        if (day.Programs.Count <= UsageLimits.MaxProgramsPerDay + Slack)
        {
            return;
        }

        var protectedPaths = new HashSet<string>(keep, StringComparer.OrdinalIgnoreCase);
        foreach (string drop in day.Programs
                     .Where(p => !protectedPaths.Contains(p.Key))
                     .OrderBy(p => p.Value.Minutes).ThenBy(p => p.Value.Launches)
                     .Take(day.Programs.Count - UsageLimits.MaxProgramsPerDay)
                     .Select(p => p.Key)
                     .ToList())
        {
            day.Programs.Remove(drop);
        }
    }

    /// <summary>Days older than the retention are dropped, sent or not; earlier days that were sent completely are dropped at once.</summary>
    internal static void PruneDays(UsageState state, DateTime localNow)
    {
        DateTime oldest = localNow.Date.AddDays(-UsageLimits.RetentionDays);
        string today = UsageLimits.DayKey(localNow);
        foreach (string key in state.Days.Keys.ToList())
        {
            if (!DateTime.TryParseExact(key, "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out DateTime date) || date < oldest)
            {
                state.Days.Remove(key);
                continue;
            }

            DayUsage day = state.Days[key];
            if (key != today && (day.Programs.Count == 0 || day.SentRevision >= day.Revision))
            {
                state.Days.Remove(key);
            }
        }
    }

    private ProgramInfo SafeLookup(string path)
    {
        try
        {
            return info.Lookup(path);
        }
        catch (Exception)
        {
            return new ProgramInfo(null, null);
        }
    }

    private static string Key(ProcessSample p) => p.Pid.ToString(CultureInfo.InvariantCulture) + ":" + p.StartTicks.ToString(CultureInfo.InvariantCulture);

    private static string? Truncate(string? value, int max)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        string trimmed = value.Trim();
        return trimmed.Length <= max ? trimmed : trimmed[..max];
    }
}
