using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Usage;

/// <summary>One running process as the meter sees it: id, start time (a process id alone is reused) and the full image path (null when unreadable).</summary>
public sealed record ProcessSample(int Pid, long StartTicks, string? Path);

/// <summary>The processes of interactive sessions (session id other than 0). Implementations must be cheap: no WMI.</summary>
public interface IProcessSource
{
    IReadOnlyList<ProcessSample> Snapshot();
}

/// <summary>Product and publisher from a file's version info (either may be null).</summary>
public sealed record ProgramInfo(string? Product, string? Publisher);

public interface IProgramInfoProvider
{
    ProgramInfo Lookup(string path);
}

/// <summary>What one program did on one day. Values are cumulative for the day.</summary>
public sealed class ProgramUsage
{
    [JsonPropertyName("exe")] public string Exe { get; set; } = string.Empty;

    [JsonPropertyName("path")] public string Path { get; set; } = string.Empty;

    [JsonPropertyName("product")] public string? Product { get; set; }

    [JsonPropertyName("publisher")] public string? Publisher { get; set; }

    [JsonPropertyName("minutes")] public int Minutes { get; set; }

    [JsonPropertyName("launches")] public int Launches { get; set; }
}

public sealed class DayUsage
{
    /// <summary>The programs by lower-cased path.</summary>
    [JsonPropertyName("programs")] public Dictionary<string, ProgramUsage> Programs { get; set; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Counts every change; a send is "done" for a day when <see cref="SentRevision"/> reached the revision the report was built from.</summary>
    [JsonPropertyName("revision")] public long Revision { get; set; }

    [JsonPropertyName("sent_revision")] public long SentRevision { get; set; }

    [JsonIgnore] public bool HasUnsentChanges => Revision > SentRevision && Programs.Count > 0;
}

/// <summary>The meter's persisted state (<c>ProgramData\DMS\usage\usage-state.json</c>).</summary>
public sealed class UsageState
{
    [JsonPropertyName("schema")] public int Schema { get; set; } = 1;

    /// <summary>The days by local date (<c>yyyy-MM-dd</c>).</summary>
    [JsonPropertyName("days")] public Dictionary<string, DayUsage> Days { get; set; } = new(StringComparer.Ordinal);

    /// <summary>The processes seen in the last sample as <c>pid:start</c>, so a restart of the service does not count them as new launches.</summary>
    [JsonPropertyName("known")] public List<string> Known { get; set; } = [];

    /// <summary>The server said 404 or 410 (it does not know the report): no attempt before this time. UTC.</summary>
    [JsonPropertyName("backoff_until")] public DateTimeOffset? BackoffUntil { get; set; }
}

public static class UsageLimits
{
    public const int MaxProgramsPerDay = 300;
    public const int RetentionDays = 7;
    public const int MaxReportsPerRequest = 7;
    public const int MaxPathLength = 400;
    public const int MaxExeLength = 200;
    public const int MaxTextLength = 200;
    public const int MaxMinutesPerDay = 1440;

    public static string DayKey(DateTime local) => local.ToString("yyyy-MM-dd", System.Globalization.CultureInfo.InvariantCulture);
}
