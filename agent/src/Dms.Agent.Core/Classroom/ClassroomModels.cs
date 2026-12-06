using System.Text.Json;
using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Classroom;

/// <summary>
/// A lab profile as the agent enforces it. Built from the signed job payload only (<see cref="ClassroomProfileParser"/>); every list is validated and
/// bounded because the values end up in the hosts file and in policy registry keys.
/// </summary>
public sealed record ClassroomProfile
{
    /// <summary><c>off</c> | <c>block</c> (kill the listed programs) | <c>allow</c> (close visible programs that are not listed). A deterrent, not security.</summary>
    public string AppMode { get; init; } = "off";

    public IReadOnlyList<string> AllowedApps { get; init; } = [];

    public IReadOnlyList<string> BlockedApps { get; init; } = [];

    /// <summary><c>off</c> | <c>deny</c> (listed sites blocked) | <c>allow</c> (only the listed sites open).</summary>
    public string WebMode { get; init; } = "off";

    public IReadOnlyList<string> WebDomains { get; init; } = [];

    public bool UsbBlock { get; init; }

    public bool ExamMode { get; init; }

    public bool BlockMessaging { get; init; }

    public int EnforceIntervalSeconds { get; init; } = 5;
}

public sealed class ClassroomPayloadException(string message) : Exception(message);

public static partial class ClassroomProfileParser
{
    public const int MaxEntries = 500;

    /// <summary>Messaging and chat programs that exam mode (and <c>block_messaging</c>) closes.</summary>
    public static readonly string[] MessagingApps =
    [
        "whatsapp", "telegram", "discord", "slack", "signal", "skype", "teams", "ms-teams", "zoom", "wechat", "viber", "element", "messenger",
    ];

    [GeneratedRegex(@"^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$")]
    private static partial Regex DomainRegex();

    [GeneratedRegex(@"^[A-Za-z0-9][A-Za-z0-9 ._+()-]{0,63}$")]
    private static partial Regex ProcessRegex();

    public static ClassroomProfile Parse(JsonElement profile)
    {
        if (profile.ValueKind != JsonValueKind.Object)
        {
            throw new ClassroomPayloadException("'profile' must be an object.");
        }

        string appMode = Enum(profile, "app_mode", ["off", "block", "allow"], "off");
        string webMode = Enum(profile, "web_mode", ["off", "deny", "allow"], "off");
        List<string> domains = Strings(profile, "web_domains").Select(NormaliseDomain).Distinct(StringComparer.Ordinal).ToList();
        if (webMode != "off" && domains.Count == 0)
        {
            throw new ClassroomPayloadException("A website allow or deny list needs at least one domain.");
        }

        int interval = profile.TryGetProperty("enforce_interval_seconds", out JsonElement iv) && iv.ValueKind == JsonValueKind.Number && iv.TryGetInt32(out int n) ? n : 5;
        return new ClassroomProfile
        {
            AppMode = appMode,
            AllowedApps = Strings(profile, "allowed_apps").Select(NormaliseProcess).Distinct(StringComparer.OrdinalIgnoreCase).ToList(),
            BlockedApps = Strings(profile, "blocked_apps").Select(NormaliseProcess).Distinct(StringComparer.OrdinalIgnoreCase).ToList(),
            WebMode = webMode,
            WebDomains = domains,
            UsbBlock = Bool(profile, "usb_block"),
            ExamMode = Bool(profile, "exam_mode"),
            BlockMessaging = Bool(profile, "block_messaging"),
            EnforceIntervalSeconds = Math.Clamp(interval, 2, 60),
        };
    }

    public static string NormaliseDomain(string raw)
    {
        string d = raw.Trim().ToLowerInvariant();
        if (d.StartsWith("*.", StringComparison.Ordinal))
        {
            d = d[2..];
        }

        if (!DomainRegex().IsMatch(d))
        {
            throw new ClassroomPayloadException($"'{Clip(raw)}' is not a valid domain name (use names such as example.com; no schemes, paths, ports or IP addresses).");
        }

        return d;
    }

    public static string NormaliseProcess(string raw)
    {
        string p = raw.Trim();
        if (p.EndsWith(".exe", StringComparison.OrdinalIgnoreCase))
        {
            p = p[..^4];
        }

        if (!ProcessRegex().IsMatch(p))
        {
            throw new ClassroomPayloadException($"'{Clip(raw)}' is not a valid program name (the file name without a path, such as chrome.exe).");
        }

        return p;
    }

    private static string Clip(string s) => s.Length > 40 ? s[..40] + "..." : s;

    private static string Enum(JsonElement obj, string name, string[] allowed, string fallback)
    {
        if (!obj.TryGetProperty(name, out JsonElement e) || e.ValueKind != JsonValueKind.String)
        {
            return fallback;
        }

        string v = (e.GetString() ?? string.Empty).Trim().ToLowerInvariant();
        return allowed.Contains(v) ? v : throw new ClassroomPayloadException($"'{name}' must be one of: {string.Join(", ", allowed)}.");
    }

    private static bool Bool(JsonElement obj, string name) => obj.TryGetProperty(name, out JsonElement e) && e.ValueKind == JsonValueKind.True;

    private static List<string> Strings(JsonElement obj, string name)
    {
        var list = new List<string>();
        if (obj.TryGetProperty(name, out JsonElement arr) && arr.ValueKind == JsonValueKind.Array)
        {
            foreach (JsonElement item in arr.EnumerateArray())
            {
                if (item.ValueKind == JsonValueKind.String && !string.IsNullOrWhiteSpace(item.GetString()))
                {
                    list.Add(item.GetString()!);
                }
            }
        }

        if (list.Count > MaxEntries)
        {
            throw new ClassroomPayloadException($"'{name}' has more than {MaxEntries} entries.");
        }

        return list;
    }
}

/// <summary>One registry value or key tree the profile changed, with what was there before so that it can be put back.</summary>
public sealed class RegistrySnapshot
{
    public string SubKey { get; set; } = string.Empty;

    /// <summary>Null for a tree snapshot (every string value of the key).</summary>
    public string? Name { get; set; }

    public bool Existed { get; set; }

    /// <summary><c>dword</c> | <c>string</c> | <c>tree</c></summary>
    public string Kind { get; set; } = "string";

    public int? DwordValue { get; set; }

    public string? StringValue { get; set; }

    public Dictionary<string, string>? TreeValues { get; set; }
}

/// <summary>What the agent persists while a lab profile is active (survives an agent restart; drives the automatic revert).</summary>
public sealed class ClassroomActiveState
{
    public string RunId { get; set; } = string.Empty;

    public DateTimeOffset AppliedAt { get; set; }

    /// <summary>The profile ends here at the latest, even when the server never sends the revert.</summary>
    public DateTimeOffset EndsAt { get; set; }

    public string ProfileJson { get; set; } = "{}";

    public List<RegistrySnapshot> Snapshots { get; set; } = [];

    public bool HostsApplied { get; set; }

    public int KilledCount { get; set; }

    public List<string> RecentKills { get; set; } = [];
}
