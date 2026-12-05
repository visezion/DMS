using System.Globalization;
using System.Xml;
using System.Xml.Linq;

namespace Dms.Agent.Core.GroupPolicy;

/// <summary>One GPO that applied to a scope (through its first applied link).</summary>
public sealed record GpoApplied(string? Guid, string Name, string? LinkSom, int LinkOrder, bool Enforced, long? VersionAd, long? VersionSysvol);

/// <summary>One GPO that was found for a scope but did not apply, with the reason (security, wmi_filter, disabled_gpo, disabled_link, inaccessible, empty).</summary>
public sealed record GpoDenied(string? Guid, string Name, string Reason, string? LinkSom);

/// <summary>One client side extension status.</summary>
public sealed record GpoExtension(string Name, string? Guid, bool Ok, long ErrorCode, string? EndTime);

/// <summary>The parsed ComputerResults or UserResults block of a <c>gpresult /x</c> file.</summary>
public sealed class GpoScopeReport
{
    public bool Found { get; set; }

    /// <summary><c>computer</c> or <c>user</c> (the block that was found).</summary>
    public string Scope { get; set; } = "computer";

    public string? Account { get; set; }

    public string? Som { get; set; }

    public string? Site { get; set; }

    public string? ReadTime { get; set; }

    public string? LastRefreshAt { get; set; }

    public bool SlowLink { get; set; }

    public List<GpoApplied> Applied { get; } = [];

    public List<GpoDenied> Denied { get; } = [];

    public List<GpoExtension> Extensions { get; } = [];

    public List<string> Errors { get; } = [];

    /// <summary>The report in the snake_case shape of the <c>gpo_report</c> result contract.</summary>
    public Dictionary<string, object?> ToDictionary() => new()
    {
        ["account"] = Account,
        ["som"] = Som,
        ["site"] = Site,
        ["read_time"] = ReadTime,
        ["last_refresh_at"] = LastRefreshAt,
        ["slow_link"] = SlowLink,
        ["applied"] = Applied.Select(a => new Dictionary<string, object?>
        {
            ["guid"] = a.Guid,
            ["name"] = a.Name,
            ["link_som"] = a.LinkSom,
            ["link_order"] = a.LinkOrder,
            ["enforced"] = a.Enforced,
            ["version_ad"] = a.VersionAd,
            ["version_sysvol"] = a.VersionSysvol,
        }).ToList(),
        ["denied"] = Denied.Select(d => new Dictionary<string, object?>
        {
            ["guid"] = d.Guid,
            ["name"] = d.Name,
            ["reason"] = d.Reason,
            ["link_som"] = d.LinkSom,
        }).ToList(),
        ["extensions"] = Extensions.Select(e => new Dictionary<string, object?>
        {
            ["name"] = e.Name,
            ["guid"] = e.Guid,
            ["status"] = e.Ok ? "ok" : "error",
            ["error_code"] = e.ErrorCode,
            ["end_time"] = e.EndTime,
        }).ToList(),
        ["errors"] = Errors.ToList(),
    };
}

/// <summary>
/// Reads the XML that <c>gpresult /x</c> writes (UTF-16 with a byte order mark). Elements are matched by local name only, so the Rsop
/// namespaces do not matter. A document with a DTD is refused with an <see cref="XmlException"/>; <c>ExtensionData</c> is skipped unread.
/// </summary>
public static class GpResultParser
{
    public const int MaxGpos = 200;
    public const int MaxExtensions = 100;
    public const int MaxStringLength = 512;
    private const string InfrastructureGuid = "{00000000-0000-0000-0000-000000000000}";

    public static GpoScopeReport ParseFile(string path)
    {
        using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read);
        return Parse(stream);
    }

    public static GpoScopeReport Parse(Stream xml)
    {
        var settings = new XmlReaderSettings
        {
            DtdProcessing = DtdProcessing.Prohibit,
            XmlResolver = null,
            MaxCharactersInDocument = 64_000_000,
            IgnoreComments = true,
            IgnoreProcessingInstructions = true,
        };
        var report = new GpoScopeReport();
        using XmlReader reader = XmlReader.Create(xml, settings);
        string? readTime = null;
        while (!reader.EOF)
        {
            if (reader.NodeType != XmlNodeType.Element)
            {
                reader.Read();
                continue;
            }

            // Both branches consume the element (the reader then sits on the next node), so no Read() here.
            if (readTime is null && reader.LocalName == "ReadTime")
            {
                readTime = Trunc(reader.ReadElementContentAsString());
            }
            else if (!report.Found && IsResults(reader.LocalName))
            {
                ParseResults(reader, report);
            }
            else
            {
                reader.Read();
            }
        }

        report.ReadTime = readTime;
        return report;
    }

    private static bool IsResults(string localName) => localName is "ComputerResults" or "UserResults";

    private static void ParseResults(XmlReader reader, GpoScopeReport report)
    {
        report.Found = true;
        report.Scope = reader.LocalName == "UserResults" ? "user" : "computer";
        var gpos = new List<XElement>();
        var extensions = new List<XElement>();
        if (!reader.IsEmptyElement)
        {
            int depth = reader.Depth;
            reader.Read();
            while (!reader.EOF && reader.Depth > depth)
            {
                if (reader.NodeType != XmlNodeType.Element)
                {
                    reader.Read();
                    continue;
                }

                switch (reader.LocalName)
                {
                    case "Name" when reader.Depth == depth + 1:
                        report.Account ??= Trunc(reader.ReadElementContentAsString());
                        break;
                    case "SOM" when reader.Depth == depth + 1:
                        report.Som ??= Trunc(reader.ReadElementContentAsString());
                        break;
                    case "Site" when reader.Depth == depth + 1:
                        report.Site ??= Trunc(reader.ReadElementContentAsString());
                        break;
                    case "SlowLink" when reader.Depth == depth + 1:
                        report.SlowLink = ParseBool(reader.ReadElementContentAsString(), false);
                        break;
                    case "GPO" when reader.Depth == depth + 1:
                        // Always consume the element, but keep only as many as the cap allows.
                        XElement gpo = (XElement)XNode.ReadFrom(reader);
                        if (gpos.Count < MaxGpos)
                        {
                            gpos.Add(gpo);
                        }

                        break;
                    case "ExtensionStatus" when reader.Depth == depth + 1:
                        XElement ext = (XElement)XNode.ReadFrom(reader);
                        if (extensions.Count < MaxExtensions)
                        {
                            extensions.Add(ext);
                        }

                        break;
                    default:
                        // ExtensionData, SearchedSOM, event details...: not needed (and potentially huge).
                        reader.Skip();
                        break;
                }
            }
        }

        foreach (XElement gpo in gpos)
        {
            AddGpo(report, gpo);
        }

        DateTime? latest = null;
        string? latestText = null;
        string? infraEnd = null;
        foreach (XElement e in extensions)
        {
            string name = Trunc(Text(e, "Name")) ?? string.Empty;
            string? guid = NormalizeGuid(Text(e, "Identifier"));
            string? end = Trunc(Text(e, "EndTime"));
            long error = ParseError(Text(e, "Error"));
            report.Extensions.Add(new GpoExtension(name, guid, error == 0, error, end));
            if (error != 0)
            {
                report.Errors.Add(Trunc($"{(name.Length == 0 ? "Extension" : name)} failed with error 0x{error:X8} ({error})")!);
            }

            if (TryParseTime(end, out DateTime when) && (latest is null || when > latest))
            {
                latest = when;
                latestText = end;
            }

            if (end is not null && (string.Equals(guid, InfrastructureGuid, StringComparison.Ordinal) || string.Equals(name, "Group Policy Infrastructure", StringComparison.OrdinalIgnoreCase)))
            {
                infraEnd ??= end;
            }
        }

        report.LastRefreshAt = infraEnd ?? latestText;
    }

    private static void AddGpo(GpoScopeReport report, XElement gpo)
    {
        string name = Trunc(Text(gpo, "Name")) ?? string.Empty;
        XElement? path = Child(gpo, "Path");
        string? guid = NormalizeGuid(path is null ? null : Text(path, "Identifier"));
        long? versionAd = ParseLong(Text(gpo, "VersionDirectory"));
        long? versionSysvol = ParseLong(Text(gpo, "VersionSysvol"));
        bool enabled = ParseBool(Text(gpo, "Enabled"), true);
        bool isValid = ParseBool(Text(gpo, "IsValid"), true);
        bool filterAllowed = ParseBool(Text(gpo, "FilterAllowed"), true);
        bool accessDenied = ParseBool(Text(gpo, "AccessDenied"), false);

        var links = gpo.Elements().Where(e => e.Name.LocalName == "Link").Select(l => new
        {
            Som = Trunc(Text(l, "SOMPath")),
            Order = (int)(ParseLong(Text(l, "SOMOrder")) ?? 0),
            Applied = (int)(ParseLong(Text(l, "AppliedOrder")) ?? 0),
            Enabled = ParseBool(Text(l, "Enabled"), true),
            NoOverride = ParseBool(Text(l, "NoOverride"), false),
        }).ToList();

        var appliedLink = links.Where(l => l.Applied > 0).OrderBy(l => l.Applied).FirstOrDefault();
        if (appliedLink is not null)
        {
            report.Applied.Add(new GpoApplied(guid, name, appliedLink.Som, appliedLink.Applied, appliedLink.NoOverride, versionAd, versionSysvol));
            return;
        }

        string reason =
            accessDenied ? "security"
            : !filterAllowed ? "wmi_filter"
            : !enabled ? "disabled_gpo"
            : links.Count > 0 && links.All(l => !l.Enabled) ? "disabled_link"
            : !isValid ? "inaccessible"
            : "empty";
        report.Denied.Add(new GpoDenied(guid, name, reason, links.FirstOrDefault()?.Som));
    }

    private static XElement? Child(XElement parent, string localName) => parent.Elements().FirstOrDefault(e => e.Name.LocalName == localName);

    private static string? Text(XElement parent, string localName) => Child(parent, localName)?.Value.Trim();

    private static string? Trunc(string? value)
    {
        if (value is null)
        {
            return null;
        }

        value = value.Trim();
        return value.Length <= MaxStringLength ? value : value[..MaxStringLength];
    }

    private static bool ParseBool(string? value, bool fallback) =>
        bool.TryParse(value?.Trim(), out bool b) ? b : fallback;

    private static long? ParseLong(string? value) =>
        long.TryParse(value?.Trim(), NumberStyles.Integer, CultureInfo.InvariantCulture, out long n) ? n : null;

    /// <summary>The extension <c>Error</c> value: decimal, or hexadecimal with a 0x prefix. Unreadable text counts as a failure.</summary>
    private static long ParseError(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return 0;
        }

        value = value.Trim();
        if (value.StartsWith("0x", StringComparison.OrdinalIgnoreCase))
        {
            return long.TryParse(value[2..], NumberStyles.HexNumber, CultureInfo.InvariantCulture, out long h) ? h : -1;
        }

        return long.TryParse(value, NumberStyles.Integer, CultureInfo.InvariantCulture, out long n) ? n : -1;
    }

    private static bool TryParseTime(string? value, out DateTime when) =>
        DateTime.TryParse(value, CultureInfo.InvariantCulture, DateTimeStyles.AdjustToUniversal | DateTimeStyles.AssumeUniversal, out when);

    /// <summary>Uppercase with braces, or <c>null</c> when there is no GUID (the local group policy has none).</summary>
    private static string? NormalizeGuid(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        string trimmed = value.Trim().Trim('{', '}');
        return Guid.TryParse(trimmed, out Guid g) ? "{" + g.ToString().ToUpperInvariant() + "}" : null;
    }
}
